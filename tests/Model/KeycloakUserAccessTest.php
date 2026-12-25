<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Tests\Model;

use Apacheborys\KeycloakPhpClient\Model\KeycloakUserAccess;
use Assert\InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class KeycloakUserAccessTest extends TestCase
{
    public function testReadsAllFlagsAsKeycloak260SendsThem(): void
    {
        $access = KeycloakUserAccess::fromArray([
            'manageGroupMembership' => true,
            'view' => true,
            'mapRoles' => false,
            'impersonate' => false,
            'manage' => true,
        ]);

        self::assertTrue($access->isManageGroupMembership());
        self::assertTrue($access->isView());
        self::assertFalse($access->isMapRoles());
        self::assertTrue($access->isManage());
    }

    /**
     * Keycloak 26.8 sends only the flags that are granted, e.g. {"manage": true} for a service account with
     * manage-users.
     */
    public function testAMissingFlagIsNotGranted(): void
    {
        $access = KeycloakUserAccess::fromArray(['manage' => true]);

        self::assertTrue($access->isManage());
        self::assertFalse($access->isView());
        self::assertFalse($access->isManageGroupMembership());
        self::assertFalse($access->isMapRoles());
        self::assertFalse($access->isImpersonate());
    }

    public function testAPresentFlagMustBeABoolean(): void
    {
        $this->expectException(InvalidArgumentException::class);

        KeycloakUserAccess::fromArray(['manage' => 'yes']);
    }
}
