<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Tests\E2E\Support;

use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\AttributeDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\UserProfileDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\AttributeValidatorType;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\DoubleValidatorDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\IntegerValidatorDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\LengthValidatorDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\MultivaluedValidatorDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\OptionsValidatorDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\PatternValidatorDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\AttributeValueDto;
use Apacheborys\KeycloakPhpClient\ValueObject\AttributePermission;

/**
 * Supplies values for user-profile attributes that the target realm requires but the suite does not
 * manage itself.
 *
 * A realm may already carry application attributes, and an attribute that is required for the
 * `admin` role makes Keycloak reject *every* user created through the Admin REST API that omits it
 * ("error-user-attribute-required"). The suite promises to be safe on realms that already use such
 * an identifier, so it has to satisfy them instead of assuming a pristine realm. This is exactly
 * what an application's own mapper does when its realm demands more than the application models.
 *
 * Values are best effort: they are derived from the attribute's validators, which the library now
 * exposes as typed DTOs. When a validator makes a value impossible to guess, the attribute is
 * reported through E2EUnsupportedRealmException so the caller can skip with an actionable message
 * instead of failing deep inside a user-creation call.
 */
final class E2ERequiredAttributes
{
    /** Attributes Keycloak always manages itself; the suite fills them through CreateUserProfileDto. */
    private const array BUILT_IN = ['username', 'email', 'firstName', 'lastName'];

    /**
     * @param list<string> $managedAttributeNames attributes the caller already sets itself
     * @return list<AttributeValueDto>
     * @throws E2EUnsupportedRealmException
     */
    public static function valuesFor(
        UserProfileDto $profile,
        array $managedAttributeNames,
        string $runId,
    ): array {
        $values = [];
        foreach ($profile->getAttributes() as $attribute) {
            if (in_array($attribute->getName(), self::BUILT_IN, true)) {
                continue;
            }

            if (in_array($attribute->getName(), $managedAttributeNames, true)) {
                continue;
            }

            if (!self::isRequiredForAdministrator($attribute)) {
                continue;
            }

            $values[] = new AttributeValueDto(
                attributeName: $attribute->getName(),
                attributeValue: self::valueSatisfying($attribute, $runId),
            );
        }

        return $values;
    }

    /**
     * Keycloak evaluates `required` against the context the user is written in. Verified against
     * Keycloak 26, creating a user through the Admin REST API without a value:
     *
     * - `{"roles": ["admin"]}` (with or without `user`) -> rejected;
     * - `{}`, required unconditionally -> rejected;
     * - `{"roles": ["user"]}` -> accepted, it only applies to self-service;
     * - `{"scopes": [...]}` -> accepted, scopes are not evaluated in the admin context.
     */
    private static function isRequiredForAdministrator(AttributeDto $attribute): bool
    {
        $required = $attribute->getRequired();
        if ($required === null) {
            return false;
        }

        return $required->isAlways()
            || in_array(AttributePermission::ADMIN->value, $required->getRoles(), true);
    }

    /**
     * @return string|list<string>
     * @throws E2EUnsupportedRealmException
     */
    private static function valueSatisfying(AttributeDto $attribute, string $runId): string|array
    {
        $options = $attribute->getValidator(AttributeValidatorType::OPTIONS);
        if ($options instanceof OptionsValidatorDto) {
            return $options->getOptions()[0];
        }

        $value = self::scalarValueSatisfying($attribute, $runId);

        $multivalued = $attribute->getValidator(AttributeValidatorType::MULTIVALUED);
        if ($multivalued instanceof MultivaluedValidatorDto) {
            return array_fill(0, max(1, $multivalued->getMin() ?? 1), $value);
        }

        return $value;
    }

    /**
     * @throws E2EUnsupportedRealmException
     */
    private static function scalarValueSatisfying(AttributeDto $attribute, string $runId): string
    {
        if ($attribute->hasValidator(AttributeValidatorType::EMAIL)) {
            return sprintf('e2e-%s-%s@example.test', $runId, strtolower($attribute->getName()));
        }

        if ($attribute->hasValidator(AttributeValidatorType::URI)) {
            return 'https://example.test/e2e';
        }

        if (
            $attribute->hasValidator(AttributeValidatorType::ISO_DATE)
            || $attribute->hasValidator(AttributeValidatorType::LOCAL_DATE)
        ) {
            return '2000-01-01';
        }

        $integer = $attribute->getValidator(AttributeValidatorType::INTEGER);
        if ($integer instanceof IntegerValidatorDto) {
            return (string) self::within($integer->getMin(), $integer->getMax());
        }

        $double = $attribute->getValidator(AttributeValidatorType::DOUBLE);
        if ($double instanceof DoubleValidatorDto) {
            return (string) self::within(
                $double->getMin() === null ? null : (int) ceil($double->getMin()),
                $double->getMax() === null ? null : (int) floor($double->getMax()),
            );
        }

        $value = self::text($attribute, $runId);

        $pattern = $attribute->getValidator(AttributeValidatorType::PATTERN);
        if ($pattern instanceof PatternValidatorDto && self::violates($pattern->getPattern(), $value)) {
            throw new E2EUnsupportedRealmException(sprintf(
                'The realm requires user-profile attribute "%s", whose pattern validator (%s) no '
                . 'value generated by the suite satisfies. Run the E2E suite against a realm without '
                . 'that requirement, or make the attribute optional for the "admin" role.',
                $attribute->getName(),
                $pattern->getPattern(),
            ));
        }

        return $value;
    }

    /**
     * A lowercase, hyphen-separated identifier: accepted by the prohibited-characters and
     * IDN-homograph validators, and by the patterns applications typically use for identifiers.
     */
    private static function text(AttributeDto $attribute, string $runId): string
    {
        $value = 'e2e-' . $runId;

        $length = $attribute->getValidator(AttributeValidatorType::LENGTH);
        if (!$length instanceof LengthValidatorDto) {
            return $value;
        }

        $max = $length->getMax();
        if ($max !== null && strlen($value) > $max) {
            $value = substr($value, 0, $max);
        }

        $min = $length->getMin();
        if ($min !== null && strlen($value) < $min) {
            $value = str_pad($value, $min, '0');
        }

        return $value;
    }

    private static function within(?int $min, ?int $max): int
    {
        $value = $min ?? 1;

        return $max !== null && $value > $max ? $max : $value;
    }

    /**
     * Keycloak patterns use Java syntax, which PCRE mostly understands; when it does not, the
     * pattern is treated as satisfied and Keycloak gets the final say.
     */
    private static function violates(string $pattern, string $value): bool
    {
        $result = @preg_match('/' . str_replace('/', '\\/', $pattern) . '/', $value);

        return $result === 0;
    }
}
