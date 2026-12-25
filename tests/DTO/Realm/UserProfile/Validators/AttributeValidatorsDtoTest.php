<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Tests\DTO\Realm\UserProfile\Validators;

use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\AttributeValidatorDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\AttributeValidatorsDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\AttributeValidatorType;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\EmailValidatorDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\LengthValidatorDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\PatternValidatorDto;
use Assert\AssertionFailedException;
use PHPUnit\Framework\TestCase;

final class AttributeValidatorsDtoTest extends TestCase
{
    public function testFromKeycloakArrayAndToKeycloakArray(): void
    {
        $dto = AttributeValidatorsDto::fromKeycloakArray(
            [
                'length' => [
                    'min' => '3',
                    'max' => '255',
                ],
                'pattern' => [
                    'pattern' => '^[0-9a-f]{8}(?:\\-[0-9a-f]{4}){3}-[0-9a-f]{12}$',
                ],
                'custom-validator' => [
                    'enabled' => true,
                ],
            ],
        );

        self::assertTrue($dto->has(AttributeValidatorType::LENGTH));
        self::assertTrue($dto->has(AttributeValidatorType::PATTERN));
        self::assertTrue($dto->has('custom-validator'));
        self::assertFalse($dto->has(AttributeValidatorType::EMAIL));
        self::assertCount(3, $dto->getValidators());
        self::assertSame(3, $dto->count());
        self::assertFalse($dto->isEmpty());

        self::assertSame(
            [
                'length' => [
                    'min' => '3',
                    'max' => '255',
                ],
                'pattern' => [
                    'pattern' => '^[0-9a-f]{8}(?:\\-[0-9a-f]{4}){3}-[0-9a-f]{12}$',
                ],
                'custom-validator' => [
                    'enabled' => true,
                ],
            ],
            $dto->toKeycloakArray(),
        );
    }

    public function testUnknownValidatorIsPreserved(): void
    {
        $dto = AttributeValidatorsDto::fromKeycloakArray(
            [
                'unknown-validator' => [],
            ],
        );

        self::assertSame(
            [
                'unknown-validator' => [],
            ],
            $dto->toKeycloakArray(),
        );
    }

    public function testGetReturnsTheTypedValidator(): void
    {
        $dto = AttributeValidatorsDto::fromKeycloakArray(['length' => ['min' => 3]]);

        $length = $dto->get(AttributeValidatorType::LENGTH);
        self::assertInstanceOf(LengthValidatorDto::class, $length);
        self::assertSame(3, $length->getMin());
        self::assertNull($dto->get(AttributeValidatorType::EMAIL));
    }

    public function testEmptyCollection(): void
    {
        $dto = new AttributeValidatorsDto();

        self::assertTrue($dto->isEmpty());
        self::assertSame(0, $dto->count());
        self::assertSame([], $dto->toKeycloakArray());
    }

    /**
     * Keycloak keys validators by type, so an attribute can never hold two of the same type.
     */
    public function testDuplicateValidatorTypeIsRejected(): void
    {
        $this->expectException(AssertionFailedException::class);

        new AttributeValidatorsDto([
            new LengthValidatorDto(min: 1),
            new LengthValidatorDto(min: 2),
        ]);
    }

    public function testWithAddsAValidatorAndKeepsDeclarationOrder(): void
    {
        $dto = new AttributeValidatorsDto([new LengthValidatorDto(min: 3)])
            ->with(new EmailValidatorDto())
            ->with(new PatternValidatorDto(pattern: '^[a-z]+$'));

        self::assertSame(
            ['length', 'email', 'pattern'],
            array_keys($dto->toKeycloakArray()),
        );
    }

    public function testWithReplacesTheValidatorOfTheSameTypeInPlace(): void
    {
        $dto = new AttributeValidatorsDto([
            new LengthValidatorDto(min: 3),
            new EmailValidatorDto(),
        ])->with(new LengthValidatorDto(min: 10, max: 20));

        self::assertSame(2, $dto->count());
        self::assertSame(
            [
                'length' => ['min' => 10, 'max' => 20],
                'email' => [],
            ],
            $dto->toKeycloakArray(),
        );
    }

    public function testWithoutRemovesAValidatorAndIgnoresAnAbsentType(): void
    {
        $dto = new AttributeValidatorsDto([
            new LengthValidatorDto(min: 3),
            new AttributeValidatorDto(type: 'custom-validator'),
        ]);

        $kept = $dto->without(AttributeValidatorType::LENGTH)->toKeycloakArray();
        self::assertSame(['custom-validator'], array_keys($kept));
        self::assertSame(['length'], array_keys($dto->without('custom-validator')->toKeycloakArray()));
        self::assertSame(2, $dto->without(AttributeValidatorType::EMAIL)->count());
    }

    public function testWithAndWithoutDoNotMutateTheOriginal(): void
    {
        $dto = new AttributeValidatorsDto([new LengthValidatorDto(min: 3)]);

        $dto->with(new EmailValidatorDto());
        $dto->without(AttributeValidatorType::LENGTH);

        self::assertSame(['length' => ['min' => 3]], $dto->toKeycloakArray());
    }
}
