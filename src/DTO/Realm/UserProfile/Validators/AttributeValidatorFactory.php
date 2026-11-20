<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators;

use Assert\AssertionFailedException;

/**
 * Turns one entry of Keycloak's `validations` map into a validator DTO.
 *
 * Reading a realm must never fail because of validator configuration the library does not expect,
 * so hydration is deliberately lenient: a known validator type whose configuration does not match
 * the typed DTO (a missing required option, a non-numeric bound, a shape added by a newer Keycloak)
 * falls back to the untyped {@see AttributeValidatorDto}, which carries the configuration verbatim.
 *
 * Declaring validators in application code is the opposite: constructing a typed DTO directly
 * validates its configuration and throws on a mistake, before anything is sent to Keycloak.
 */
final readonly class AttributeValidatorFactory
{
    /**
     * @param array<string, mixed> $config
     */
    public static function fromTypeAndConfig(string $type, array $config): AttributeValidatorInterface
    {
        $knownType = AttributeValidatorType::tryFrom($type);
        if ($knownType === null) {
            return AttributeValidatorDto::fromTypeAndConfig(type: $type, config: $config);
        }

        try {
            return self::typed(type: $knownType, config: $config);
        } catch (AssertionFailedException) {
            return AttributeValidatorDto::fromTypeAndConfig(type: $type, config: $config);
        }
    }

    /**
     * @param array<string, mixed> $config
     * @throws AssertionFailedException
     */
    private static function typed(AttributeValidatorType $type, array $config): AttributeValidatorInterface
    {
        return match ($type) {
            AttributeValidatorType::LENGTH => LengthValidatorDto::fromConfig($config),
            AttributeValidatorType::DOUBLE => DoubleValidatorDto::fromConfig($config),
            AttributeValidatorType::EMAIL => EmailValidatorDto::fromConfig($config),
            AttributeValidatorType::INTEGER => IntegerValidatorDto::fromConfig($config),
            AttributeValidatorType::ISO_DATE => IsoDateValidatorDto::fromConfig($config),
            AttributeValidatorType::LOCAL_DATE => LocalDateValidatorDto::fromConfig($config),
            AttributeValidatorType::MULTIVALUED => MultivaluedValidatorDto::fromConfig($config),
            AttributeValidatorType::OPTIONS => OptionsValidatorDto::fromConfig($config),
            AttributeValidatorType::PATTERN => PatternValidatorDto::fromConfig($config),
            AttributeValidatorType::PERSON_NAME_PROHIBITED_CHARACTERS
                => PersonNameProhibitedCharactersValidatorDto::fromConfig($config),
            AttributeValidatorType::UP_USERNAME_NOT_IDN_HOMOGRAPH
                => UpUsernameNotIdnHomographValidatorDto::fromConfig($config),
            AttributeValidatorType::URI => UriValidatorDto::fromConfig($config),
            AttributeValidatorType::USERNAME_PROHIBITED_CHARACTERS
                => UsernameProhibitedCharactersValidatorDto::fromConfig($config),
        };
    }
}
