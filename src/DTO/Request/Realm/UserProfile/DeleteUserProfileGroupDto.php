<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile;

use Assert\Assert;

final readonly class DeleteUserProfileGroupDto
{
    public function __construct(
        private string $realm,
        private string $groupName,
    ) {
        Assert::that($this->realm)->notEmpty();
        Assert::that($this->groupName)->notEmpty();
    }

    public function getRealm(): string
    {
        return $this->realm;
    }

    public function getGroupName(): string
    {
        return $this->groupName;
    }
}
