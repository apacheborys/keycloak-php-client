<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Entity;

use Assert\Assert;
use JsonException;

/**
 * One of a user's credentials as Keycloak lists them, without its secret: its type, and for a password the
 * algorithm of its hash (Keycloak's own `argon2`, `pbkdf2-sha512`, or a legacy-hash id such as `php-bcrypt`).
 * The legacy-credential report counts users by it (keycloak-cluster TDD-010 §4.5).
 */
final readonly class KeycloakUserCredential
{
    public function __construct(
        private string $id,
        private string $type,
        private ?string $algorithm,
        private ?int $createdDate,
    ) {}

    /**
     * @param array<string, mixed> $data an entry of GET /users/{id}/credentials
     */
    public static function fromArray(array $data): self
    {
        Assert::that($data)->keyExists('id')->keyExists('type');
        Assert::that($data['id'])->string()->notBlank();
        Assert::that($data['type'])->string()->notBlank();
        $createdDate = $data['createdDate'] ?? null;

        return new self(
            id: $data['id'],
            type: $data['type'],
            algorithm: self::algorithm($data['credentialData'] ?? null),
            createdDate: is_int($createdDate) ? $createdDate : null,
        );
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function isPassword(): bool
    {
        return $this->type === 'password';
    }

    /**
     * The hash algorithm of a password credential; null for other types or when Keycloak does not say.
     */
    public function getAlgorithm(): ?string
    {
        return $this->algorithm;
    }

    /**
     * Milliseconds since the epoch, when Keycloak gives it.
     */
    public function getCreatedDate(): ?int
    {
        return $this->createdDate;
    }

    /**
     * Keycloak sends `credentialData` as a JSON string.
     */
    private static function algorithm(mixed $credentialData): ?string
    {
        if (!is_string($credentialData) || $credentialData === '') {
            return null;
        }

        try {
            $decoded = json_decode($credentialData, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        $algorithm = is_array($decoded) ? ($decoded['algorithm'] ?? null) : null;

        return is_string($algorithm) && $algorithm !== '' ? $algorithm : null;
    }
}
