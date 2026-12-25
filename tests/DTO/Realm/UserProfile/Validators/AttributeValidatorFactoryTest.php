<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Tests\DTO\Realm\UserProfile\Validators;

use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\AttributeValidatorDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\AttributeValidatorFactory;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\AttributeValidatorType;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\LengthValidatorDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\OptionsValidatorDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\PatternValidatorDto;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AttributeValidatorFactoryTest extends TestCase
{
    public function testKnownValidatorIsHydratedIntoItsTypedDto(): void
    {
        $validator = AttributeValidatorFactory::fromTypeAndConfig('length', ['min' => 3, 'max' => 255]);

        self::assertInstanceOf(LengthValidatorDto::class, $validator);
        self::assertSame(3, $validator->getMin());
        self::assertSame(255, $validator->getMax());
    }

    public function testUnknownValidatorFallsBackToTheUntypedDto(): void
    {
        $validator = AttributeValidatorFactory::fromTypeAndConfig('custom-validator', ['enabled' => true]);

        self::assertInstanceOf(AttributeValidatorDto::class, $validator);
        self::assertSame('custom-validator', $validator->getType());
        self::assertNull($validator->getKnownType());
        self::assertSame(['enabled' => true], $validator->getConfig());
    }

    /**
     * Reading a realm must never fail because of configuration the typed DTO rejects; the
     * configuration is kept verbatim so that writing the profile back does not change it.
     *
     * @param array<string, mixed> $config
     */
    #[DataProvider('unsupportedConfigurationProvider')]
    public function testKnownTypeWithUnsupportedConfigurationFallsBackAndKeepsItVerbatim(
        string $type,
        array $config,
    ): void {
        $validator = AttributeValidatorFactory::fromTypeAndConfig($type, $config);

        self::assertInstanceOf(AttributeValidatorDto::class, $validator);
        self::assertSame($type, $validator->getType());
        self::assertSame(AttributeValidatorType::from($type), $validator->getKnownType());
        self::assertSame($config, $validator->getConfig());
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function unsupportedConfigurationProvider(): iterable
    {
        yield 'pattern without a pattern' => ['pattern', ['error-message' => 'nope']];
        yield 'options without options' => ['options', []];
        yield 'length with a non-numeric bound' => ['length', ['min' => 'three']];
        yield 'length with an impossible range' => ['length', ['min' => 9, 'max' => 1]];
        yield 'uri with a non-boolean flag' => ['uri', ['allowFragment' => 'perhaps']];
    }

    public function testTypedHydrationIsLosslessForEveryBuiltInValidatorOfAStockRealm(): void
    {
        // Exactly what Keycloak 26 returns for the default attributes of a fresh realm.
        $validations = [
            'length' => ['min' => 3, 'max' => 255],
            'username-prohibited-characters' => [],
            'up-username-not-idn-homograph' => [],
            'email' => [],
            'person-name-prohibited-characters' => [],
        ];

        foreach ($validations as $type => $config) {
            $validator = AttributeValidatorFactory::fromTypeAndConfig($type, $config);

            self::assertNotInstanceOf(AttributeValidatorDto::class, $validator, $type);
            self::assertSame($config, $validator->getConfig(), $type);
        }
    }

    public function testDeclaredTypedValidatorsRoundTripThroughTheFactory(): void
    {
        $declared = [
            new PatternValidatorDto(pattern: '^[a-z]+$', errorMessage: 'only-lowercase'),
            new OptionsValidatorDto(options: ['alpha', 'beta']),
        ];

        foreach ($declared as $validator) {
            $hydrated = AttributeValidatorFactory::fromTypeAndConfig(
                $validator->getType(),
                $validator->getConfig(),
            );

            self::assertEquals($validator, $hydrated);
        }
    }
}
