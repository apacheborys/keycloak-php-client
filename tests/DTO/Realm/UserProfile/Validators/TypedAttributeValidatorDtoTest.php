<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Tests\DTO\Realm\UserProfile\Validators;

use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\AttributeValidatorInterface;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\AttributeValidatorType;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\DoubleValidatorDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\EmailValidatorDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\IntegerValidatorDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\IsoDateValidatorDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\LengthValidatorDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\LocalDateValidatorDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\MultivaluedValidatorDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\OptionsValidatorDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\PatternValidatorDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\PersonNameProhibitedCharactersValidatorDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\UpUsernameNotIdnHomographValidatorDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\UriValidatorDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\UsernameProhibitedCharactersValidatorDto;
use Assert\AssertionFailedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Covers the typed DTO for every validator type the library models.
 *
 * The configuration shapes asserted here are the ones Keycloak 26 publishes for its built-in
 * validators under `componentTypes["org.keycloak.validate.Validator"]` in /admin/serverinfo.
 */
final class TypedAttributeValidatorDtoTest extends TestCase
{
    /**
     * @return iterable<string, array{AttributeValidatorInterface, AttributeValidatorType, array<string, mixed>}>
     */
    public static function typedValidatorProvider(): iterable
    {
        yield 'length' => [
            new LengthValidatorDto(min: 3, max: 255, trimDisabled: true),
            AttributeValidatorType::LENGTH,
            ['min' => 3, 'max' => 255, 'trim-disabled' => true],
        ];
        yield 'integer' => [
            new IntegerValidatorDto(min: -10, max: 10),
            AttributeValidatorType::INTEGER,
            ['min' => -10, 'max' => 10],
        ];
        yield 'double' => [
            new DoubleValidatorDto(min: 0.5, max: 99.5),
            AttributeValidatorType::DOUBLE,
            ['min' => 0.5, 'max' => 99.5],
        ];
        yield 'multivalued' => [
            new MultivaluedValidatorDto(min: 1, max: 3),
            AttributeValidatorType::MULTIVALUED,
            ['min' => 1, 'max' => 3],
        ];
        yield 'email' => [
            new EmailValidatorDto(maxLocalLength: 64),
            AttributeValidatorType::EMAIL,
            ['max-local-length' => 64],
        ];
        yield 'pattern' => [
            new PatternValidatorDto(pattern: '^[a-z]+$', errorMessage: 'only-lowercase'),
            AttributeValidatorType::PATTERN,
            ['pattern' => '^[a-z]+$', 'error-message' => 'only-lowercase'],
        ];
        yield 'options' => [
            new OptionsValidatorDto(options: ['alpha', 'beta']),
            AttributeValidatorType::OPTIONS,
            ['options' => ['alpha', 'beta']],
        ];
        yield 'uri' => [
            new UriValidatorDto(allowedSchemes: ['https'], allowFragment: false, requireValidUrl: true),
            AttributeValidatorType::URI,
            ['allowedSchemes' => ['https'], 'allowFragment' => false, 'requireValidUrl' => true],
        ];
        yield 'iso-date' => [
            new IsoDateValidatorDto(),
            AttributeValidatorType::ISO_DATE,
            [],
        ];
        yield 'local-date' => [
            new LocalDateValidatorDto(),
            AttributeValidatorType::LOCAL_DATE,
            [],
        ];
        yield 'person-name-prohibited-characters' => [
            new PersonNameProhibitedCharactersValidatorDto(errorMessage: 'bad-name'),
            AttributeValidatorType::PERSON_NAME_PROHIBITED_CHARACTERS,
            ['error-message' => 'bad-name'],
        ];
        yield 'username-prohibited-characters' => [
            new UsernameProhibitedCharactersValidatorDto(),
            AttributeValidatorType::USERNAME_PROHIBITED_CHARACTERS,
            [],
        ];
        yield 'up-username-not-idn-homograph' => [
            new UpUsernameNotIdnHomographValidatorDto(errorMessage: 'homograph'),
            AttributeValidatorType::UP_USERNAME_NOT_IDN_HOMOGRAPH,
            ['error-message' => 'homograph'],
        ];
    }

    /**
     * @param array<string, mixed> $expectedConfig
     */
    #[DataProvider('typedValidatorProvider')]
    public function testTypedValidatorEncodesKeycloakConfig(
        AttributeValidatorInterface $validator,
        AttributeValidatorType $expectedType,
        array $expectedConfig,
    ): void {
        self::assertSame($expectedType->value, $validator->getType());
        self::assertSame($expectedType, $validator->getKnownType());
        self::assertSame($expectedConfig, $validator->getConfig());
        self::assertSame(
            ['type' => $expectedType->value, 'config' => $expectedConfig],
            $validator->toArray(),
        );
    }

    /**
     * Every validator type the enum knows must have a typed DTO, otherwise the enum case is
     * reachable only through the untyped fallback.
     */
    public function testEveryKnownValidatorTypeHasATypedDto(): void
    {
        $covered = [];
        foreach (self::typedValidatorProvider() as [$validator, $type, $_config]) {
            $covered[] = $type->value;
        }

        self::assertSame(
            self::sorted(
                array_map(
                    static fn (AttributeValidatorType $case): string => $case->value,
                    AttributeValidatorType::cases(),
                ),
            ),
            self::sorted($covered),
        );
    }

    public function testGettersConvertStringConfigurationComingFromTheAdminConsole(): void
    {
        $length = LengthValidatorDto::fromConfig(['min' => '3', 'max' => '255', 'trim-disabled' => 'true']);

        self::assertSame(3, $length->getMin());
        self::assertSame(255, $length->getMax());
        self::assertTrue($length->isTrimDisabled());
    }

    /**
     * Keycloak stores whatever representation it was given, so the library must not silently
     * rewrite someone else's document: strings stay strings, numbers stay numbers.
     */
    public function testScalarRepresentationSurvivesAReadModifyWriteCycle(): void
    {
        self::assertSame(
            ['min' => '3', 'max' => 255],
            LengthValidatorDto::fromConfig(['min' => '3', 'max' => 255])->getConfig(),
        );
        self::assertSame(
            ['min' => '0.5'],
            DoubleValidatorDto::fromConfig(['min' => '0.5'])->getConfig(),
        );
        self::assertSame(
            ['allowFragment' => 'false'],
            UriValidatorDto::fromConfig(['allowFragment' => 'false'])->getConfig(),
        );
    }

    public function testUnknownConfigurationKeysArePreserved(): void
    {
        $validator = LengthValidatorDto::fromConfig(
            ['min' => 3, 'future-keycloak-option' => ['nested' => true]],
        );

        self::assertSame(3, $validator->getMin());
        self::assertSame(['future-keycloak-option' => ['nested' => true]], $validator->getExtra());
        self::assertSame(
            ['min' => 3, 'future-keycloak-option' => ['nested' => true]],
            $validator->getConfig(),
        );
    }

    public function testOptionsValidatorAnswersWhetherAValueIsAllowed(): void
    {
        $validator = new OptionsValidatorDto(options: ['alpha', 'beta']);

        self::assertTrue($validator->allows('alpha'));
        self::assertFalse($validator->allows('gamma'));
    }

    public function testUnsetOptionsAreOmittedInsteadOfSentAsNull(): void
    {
        self::assertSame(['max' => 255], new LengthValidatorDto(max: 255)->getConfig());
        self::assertSame([], new EmailValidatorDto()->getConfig());
    }

    /**
     * @return iterable<string, array{callable(): mixed}>
     */
    public static function invalidDeclarationProvider(): iterable
    {
        yield 'length min greater than max' => [static fn (): mixed => new LengthValidatorDto(min: 10, max: 3)];
        yield 'length negative min' => [static fn (): mixed => new LengthValidatorDto(min: -1)];
        yield 'length non-numeric min' => [static fn (): mixed => new LengthValidatorDto(min: 'three')];
        yield 'length fractional min' => [static fn (): mixed => new LengthValidatorDto(min: '1.5')];
        yield 'integer min greater than max' => [static fn (): mixed => new IntegerValidatorDto(min: 2, max: 1)];
        yield 'double non-numeric max' => [static fn (): mixed => new DoubleValidatorDto(max: 'high')];
        yield 'double min greater than max' => [static fn (): mixed => new DoubleValidatorDto(min: 1.5, max: 1.4)];
        yield 'multivalued negative max' => [static fn (): mixed => new MultivaluedValidatorDto(max: '-2')];
        yield 'email negative local length' => [static fn (): mixed => new EmailValidatorDto(maxLocalLength: -1)];
        yield 'blank pattern' => [static fn (): mixed => new PatternValidatorDto(pattern: '')];
        yield 'blank pattern error message' => [
            static fn (): mixed => new PatternValidatorDto(pattern: '^a$', errorMessage: ''),
        ];
        yield 'pattern config without pattern' => [static fn (): mixed => PatternValidatorDto::fromConfig([])];
        yield 'empty options' => [static fn (): mixed => new OptionsValidatorDto(options: [])];
        yield 'blank option' => [static fn (): mixed => new OptionsValidatorDto(options: ['alpha', ''])];
        yield 'duplicate options' => [static fn (): mixed => new OptionsValidatorDto(options: ['a', 'b', 'a'])];
        yield 'options config without options' => [static fn (): mixed => OptionsValidatorDto::fromConfig([])];
        yield 'uri empty scheme list' => [static fn (): mixed => new UriValidatorDto(allowedSchemes: [])];
        yield 'uri non-boolean flag' => [
            static fn (): mixed => UriValidatorDto::fromConfig(['allowFragment' => 'perhaps']),
        ];
        yield 'typed option passed as extra' => [
            static fn (): mixed => new LengthValidatorDto(min: 3, extra: ['min' => 4]),
        ];
    }

    /**
     * @param callable(): mixed $declaration
     */
    #[DataProvider('invalidDeclarationProvider')]
    public function testInvalidDeclarationIsRejected(callable $declaration): void
    {
        $this->expectException(AssertionFailedException::class);

        $declaration();
    }

    /**
     * @param list<string> $values
     * @return list<string>
     */
    private static function sorted(array $values): array
    {
        sort($values);

        return array_values($values);
    }
}
