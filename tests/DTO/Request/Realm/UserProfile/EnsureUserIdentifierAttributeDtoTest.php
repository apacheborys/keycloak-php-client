<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Tests\DTO\Request\Realm\UserProfile;

use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\AttributeValidatorsDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\AttributeValidatorType;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\LengthValidatorDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\EnsureUserIdentifierAttributeDto;
use Apacheborys\KeycloakPhpClient\ValueObject\AttributeRequirement;
use Assert\InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class EnsureUserIdentifierAttributeDtoTest extends TestCase
{
    public function testGettersAndDefaults(): void
    {
        $dto = new EnsureUserIdentifierAttributeDto(
            attributeName: 'external-user-id',
            displayName: 'External user id',
            createIfMissing: true,
            exposeInJwt: true,
        );

        self::assertSame('external-user-id', $dto->getAttributeName());
        self::assertSame('External user id', $dto->getDisplayName());
        self::assertTrue($dto->shouldCreateIfMissing());
        self::assertTrue($dto->shouldExposeInJwt());
        self::assertSame('profile', $dto->getClientScopeName());
        self::assertSame('external_user_id', $dto->getJwtClaimName());
        self::assertSame('External user id attribute', $dto->getProtocolMapperName());
        self::assertNull($dto->getValidators());
        self::assertFalse($dto->hasDeclaredValidators());
    }

    public function testDeclaredValidatorsAreExposed(): void
    {
        $dto = new EnsureUserIdentifierAttributeDto(
            attributeName: 'external-user-id',
            displayName: 'External user id',
            validators: new AttributeValidatorsDto([new LengthValidatorDto(min: 3, max: 36)]),
        );

        self::assertTrue($dto->hasDeclaredValidators());
        self::assertTrue($dto->getValidators()?->has(AttributeValidatorType::LENGTH));
        self::assertSame(['length' => ['min' => 3, 'max' => 36]], $dto->getValidators()?->toKeycloakArray());
    }

    public function testExplicitClaimAndProtocolMapperNames(): void
    {
        $dto = new EnsureUserIdentifierAttributeDto(
            attributeName: 'external-user-id',
            displayName: 'External user id',
            createIfMissing: false,
            exposeInJwt: true,
            clientScopeName: 'backend-dedicated',
            jwtClaimName: 'external_user_id_custom',
            protocolMapperName: 'External user id mapper',
        );

        self::assertSame('backend-dedicated', $dto->getClientScopeName());
        self::assertSame('external_user_id_custom', $dto->getJwtClaimName());
        self::assertSame('External user id mapper', $dto->getProtocolMapperName());
    }

    public function testBlankAttributeNameThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new EnsureUserIdentifierAttributeDto(
            attributeName: '',
            displayName: 'External user id',
        );
    }

    public function testRequirementIsUndeclaredByDefault(): void
    {
        $dto = new EnsureUserIdentifierAttributeDto(attributeName: 'external-user-id', displayName: 'External');

        self::assertNull($dto->getRequirement());
        self::assertFalse($dto->hasDeclaredRequirement());
    }

    public function testDeclaredRequirementIsExposed(): void
    {
        $requirement = AttributeRequirement::optional();
        $dto = new EnsureUserIdentifierAttributeDto(
            attributeName: 'external-user-id',
            displayName: 'External',
            requirement: $requirement,
        );

        self::assertSame($requirement, $dto->getRequirement());
        self::assertTrue($dto->hasDeclaredRequirement());
    }
}
