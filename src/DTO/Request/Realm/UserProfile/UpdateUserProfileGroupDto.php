<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile;

use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\UserProfileGroupDto;
use Assert\Assert;

readonly final class UpdateUserProfileGroupDto
{
    public function __construct(
        private string $realm,
        private UserProfileGroupDto $group,
    ) {
        Assert::that($this->realm)->notEmpty();
    }

    public function getRealm(): string
    {
        return $this->realm;
    }

    public function getGroup(): UserProfileGroupDto
    {
        return $this->group;
    }
}
