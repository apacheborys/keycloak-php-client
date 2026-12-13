<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Tests\DTO\Request\Realm\UserProfile;

use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\UserProfileGroupDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\CreateUserProfileGroupDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\DeleteUserProfileGroupDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\UpdateUserProfileGroupDto;
use Assert\InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class UserProfileGroupRequestDtoTest extends TestCase
{
    public function testCreateCarriesRealmAndGroup(): void
    {
        $group = new UserProfileGroupDto(name: 'company', displayHeader: 'Company');
        $dto = new CreateUserProfileGroupDto(realm: 'master', group: $group);

        self::assertSame('master', $dto->getRealm());
        self::assertSame($group, $dto->getGroup());
    }

    public function testUpdateCarriesRealmAndGroup(): void
    {
        $group = new UserProfileGroupDto(name: 'company');
        $dto = new UpdateUserProfileGroupDto(realm: 'master', group: $group);

        self::assertSame('master', $dto->getRealm());
        self::assertSame($group, $dto->getGroup());
    }

    public function testDeleteCarriesRealmAndGroupName(): void
    {
        $dto = new DeleteUserProfileGroupDto(realm: 'master', groupName: 'company');

        self::assertSame('master', $dto->getRealm());
        self::assertSame('company', $dto->getGroupName());
    }

    public function testBlankRealmIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new CreateUserProfileGroupDto(realm: '', group: new UserProfileGroupDto(name: 'company'));
    }

    public function testBlankGroupNameIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new DeleteUserProfileGroupDto(realm: 'master', groupName: '');
    }
}
