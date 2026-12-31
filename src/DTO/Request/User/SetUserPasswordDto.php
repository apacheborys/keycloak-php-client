<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\DTO\Request\User;

use Assert\Assert;
use Ramsey\Uuid\UuidInterface;

/**
 * Sets a user's password by Keycloak id, without reading the user first: the forward of a password changed in the
 * app (keycloak-cluster ADR 0020, TDD-010 §4.4). Keycloak hashes it with its own algorithm.
 */
final readonly class SetUserPasswordDto
{
    public function __construct(
        private string $realm,
        private UuidInterface $userId,
        #[\SensitiveParameter]
        private string $password,
        private bool $temporary = false,
    ) {
        Assert::that($this->realm)->notBlank();
        Assert::that($this->password)->notBlank();
    }

    public function getRealm(): string
    {
        return $this->realm;
    }

    public function getUserId(): UuidInterface
    {
        return $this->userId;
    }

    public function getPassword(): string
    {
        return $this->password;
    }

    public function isTemporary(): bool
    {
        return $this->temporary;
    }
}
