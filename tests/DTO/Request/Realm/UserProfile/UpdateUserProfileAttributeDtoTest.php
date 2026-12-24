<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Tests\DTO\Request\Realm\UserProfile;

use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\AttributeDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\UpdateUserProfileAttributeDto;
use Assert\InvalidArgumentException;
use Apacheborys\KeycloakPhpClient\ValueObject\AttributeRequirement;
use PHPUnit\Framework\TestCase;

final class UpdateUserProfileAttributeDtoTest extends TestCase
{
    public function testGetters(): void
    {
        $attribute = new AttributeDto(name: 'external-user-id');
        $dto = new UpdateUserProfileAttributeDto(
            realm: 'master',
            attribute: $attribute,
        );

        self::assertSame('master', $dto->getRealm());
        self::assertSame($attribute, $dto->getAttribute());
    }

    public function testEmptyRealmThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new UpdateUserProfileAttributeDto(
            realm: '',
            attribute: new AttributeDto(name: 'external-user-id'),
        );
    }

    public function testRequirementIsUndeclaredUnlessGiven(): void
    {
        $attribute = new AttributeDto(name: 'external-user-id');
        $requirement = AttributeRequirement::optional();

        self::assertNull((new UpdateUserProfileAttributeDto(realm: 'master', attribute: $attribute))->getRequirement());
        self::assertSame(
            $requirement,
            (new UpdateUserProfileAttributeDto(realm: 'master', attribute: $attribute, requirement: $requirement))
                ->getRequirement(),
        );
    }
}
