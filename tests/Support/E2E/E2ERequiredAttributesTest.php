<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Tests\Support\E2E;

use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\UserProfileDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\AttributeValueDto;
use Apacheborys\KeycloakPhpClient\Tests\E2E\Support\E2ERequiredAttributes;
use Apacheborys\KeycloakPhpClient\Tests\E2E\Support\E2EUnsupportedRealmException;
use PHPUnit\Framework\TestCase;

/**
 * E2ERequiredAttributes decides whether the E2E suite can create users in a given realm at all, and
 * the rule it encodes (which `required` declaration blocks an administrator) was derived from a real
 * Keycloak. The e2e suite itself is opt-in, so this is verified here, in `composer test`, where a
 * regression cannot go unnoticed.
 */
final class E2ERequiredAttributesTest extends TestCase
{
    public function testAttributesKeycloakDoesNotDemandFromAnAdministratorAreSkipped(): void
    {
        $profile = self::profile([
            // Built-in attributes are filled through CreateUserProfileDto.
            ['name' => 'username', 'required' => []],
            ['name' => 'email', 'required' => []],
            // Not required at all.
            ['name' => 'optional-attribute'],
            // Required only when the user edits their own profile.
            ['name' => 'self-service-only', 'required' => ['roles' => ['user']]],
            // Required only for a login request carrying that scope; not evaluated for an administrator.
            ['name' => 'scope-driven', 'required' => ['scopes' => ['profile']]],
            // Required, but the test sets it itself.
            ['name' => 'e2e-managed', 'required' => ['roles' => ['admin']]],
        ]);

        self::assertSame(
            [],
            E2ERequiredAttributes::valuesFor($profile, ['e2e-managed'], 'abcd1234'),
        );
    }

    /**
     * @param array<string, mixed> $required
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('administratorRequiredProvider')]
    public function testAttributesKeycloakDemandsFromAnAdministratorAreFilled(array $required): void
    {
        $profile = self::profile([['name' => 'external-user-id', 'required' => $required]]);

        $values = E2ERequiredAttributes::valuesFor($profile, [], 'abcd1234');

        self::assertCount(1, $values);
        self::assertSame('external-user-id', $values[0]->getAttributeName());
        self::assertSame(['e2e-abcd1234'], $values[0]->getNormalizedValues());
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function administratorRequiredProvider(): iterable
    {
        yield 'required for admin and user' => [['roles' => ['admin', 'user']]];
        yield 'required for admin only' => [['roles' => ['admin']]];
        yield 'required unconditionally' => [[]];
    }

    /**
     * @param array<string, array<string, mixed>> $validations
     * @param string|list<string> $expected
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('validatorProvider')]
    public function testGeneratedValueSatisfiesTheAttributeValidators(
        array $validations,
        string|array $expected,
    ): void {
        $profile = self::profile([
            ['name' => 'constrained', 'required' => [], 'validations' => $validations],
        ]);

        $values = E2ERequiredAttributes::valuesFor($profile, [], 'abcd1234');

        self::assertSame((array) $expected, $values[0]->getNormalizedValues());
    }

    /**
     * @return iterable<string, array{array<string, array<string, mixed>>, string|list<string>}>
     */
    public static function validatorProvider(): iterable
    {
        yield 'options picks an allowed one' => [
            ['options' => ['options' => ['alpha', 'beta']]],
            'alpha',
        ];
        yield 'options wins over length' => [
            ['options' => ['options' => ['alpha']], 'length' => ['min' => 20]],
            'alpha',
        ];
        yield 'length truncates' => [
            ['length' => ['max' => 6]],
            'e2e-ab',
        ];
        yield 'length pads' => [
            ['length' => ['min' => 15]],
            'e2e-abcd1234000',
        ];
        yield 'email' => [
            ['email' => []],
            'e2e-abcd1234-constrained@example.test',
        ];
        yield 'uri' => [
            ['uri' => []],
            'https://example.test/e2e',
        ];
        yield 'iso-date' => [
            ['iso-date' => []],
            '2000-01-01',
        ];
        yield 'integer honours the lower bound' => [
            ['integer' => ['min' => 10, 'max' => 20]],
            '10',
        ];
        yield 'integer honours the upper bound' => [
            ['integer' => ['max' => 0]],
            '0',
        ];
        yield 'double honours the lower bound' => [
            ['double' => ['min' => 2.5]],
            '3',
        ];
        yield 'multivalued provides as many values as required' => [
            ['multivalued' => ['min' => 2, 'max' => 5]],
            ['e2e-abcd1234', 'e2e-abcd1234'],
        ];
        yield 'a matching pattern is accepted' => [
            ['pattern' => ['pattern' => '^[a-z0-9-]+$']],
            'e2e-abcd1234',
        ];
        yield 'prohibited characters and homograph validators accept the value' => [
            ['username-prohibited-characters' => [], 'up-username-not-idn-homograph' => []],
            'e2e-abcd1234',
        ];
        yield 'an unknown custom validator is attempted rather than refused' => [
            ['acme-custom-validator' => ['flag' => true]],
            'e2e-abcd1234',
        ];
    }

    public function testAnImpossiblePatternIsReportedAsAnUnsupportedRealm(): void
    {
        $profile = self::profile([
            [
                'name' => 'serial-number',
                'required' => [],
                'validations' => ['pattern' => ['pattern' => '^[0-9]{10}$']],
            ],
        ]);

        $this->expectException(E2EUnsupportedRealmException::class);
        $this->expectExceptionMessageIsOrContains('serial-number');

        E2ERequiredAttributes::valuesFor($profile, [], 'abcd1234');
    }

    public function testAnUncompilablePatternLeavesTheDecisionToKeycloak(): void
    {
        $profile = self::profile([
            [
                'name' => 'java-only',
                'required' => [],
                // PCRE cannot compile this, so the suite must not claim the value violates it.
                'validations' => ['pattern' => ['pattern' => '^[a-z']],
            ],
        ]);

        $values = E2ERequiredAttributes::valuesFor($profile, [], 'abcd1234');

        self::assertSame(['e2e-abcd1234'], $values[0]->getNormalizedValues());
    }

    public function testEveryRequiredAttributeIsReturnedInProfileOrder(): void
    {
        $profile = self::profile([
            ['name' => 'first', 'required' => []],
            ['name' => 'skipped'],
            ['name' => 'second', 'required' => ['roles' => ['admin']]],
        ]);

        self::assertSame(
            ['first', 'second'],
            array_map(
                static fn (AttributeValueDto $value): string => $value->getAttributeName(),
                E2ERequiredAttributes::valuesFor($profile, [], 'abcd1234'),
            ),
        );
    }

    /**
     * @param list<array<string, mixed>> $attributes
     */
    private static function profile(array $attributes): UserProfileDto
    {
        return UserProfileDto::fromArray(['attributes' => $attributes]);
    }
}
