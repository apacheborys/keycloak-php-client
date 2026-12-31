<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\DTO\Request\User;

use Assert\Assert;
use Ramsey\Uuid\UuidInterface;

/**
 * Reads a user's credentials: the legacy-credential report counts them by algorithm (keycloak-cluster TDD-010 §4.5).
 */
final readonly class GetUserCredentialsDto
{
    public function __construct(
        private string $realm,
        private UuidInterface $userId,
    ) {
        Assert::that($this->realm)->notBlank();
    }

    public function getRealm(): string
    {
        return $this->realm;
    }

    public function getUserId(): UuidInterface
    {
        return $this->userId;
    }
}
