<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile;

use Assert\Assert;

/**
 * Keycloak `selector` of a user-profile attribute - the Admin Console's **Enabled when**.
 *
 * The attribute is available when at least one of the configured client scopes is applied in the
 * login request; both default and optional scopes of the request are evaluated. In the admin and
 * account console contexts scopes are not evaluated, so the attribute is always available there
 * (subject to permissions).
 *
 * An absent selector, or one without scopes, means "always enabled". Keycloak rejects a scope that
 * is not a client scope of the realm.
 */
final readonly class AttributeSelectorDto
{
    /**
     * @param list<string> $scopes
     * @param array<string, mixed> $extra
     */
    public function __construct(
        private array $scopes = [],
        private array $extra = [],
    ) {
        foreach ($this->scopes as $scope) {
            Assert::that($scope)->string()->notBlank();
        }

        foreach ($this->extra as $key => $value) {
            Assert::that($key)->string()->notBlank();
            $_ = $value;
        }
    }

    /**
     * @return list<string>
     */
    public function getScopes(): array
    {
        return $this->scopes;
    }

    /**
     * @return array<string, mixed>
     */
    public function getExtra(): array
    {
        return $this->extra;
    }

    public function isAlways(): bool
    {
        return $this->scopes === [];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = $this->extra;

        if ($this->scopes !== []) {
            $data['scopes'] = $this->scopes;
        } else {
            unset($data['scopes']);
        }

        return $data;
    }

    public function withPreservedUnknownFieldsFrom(self $selector): self
    {
        return new self(
            scopes: $this->scopes,
            extra: array_replace($selector->extra, $this->extra),
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            scopes: self::normalizeScopes(data: $data['scopes'] ?? []),
            extra: self::extractExtra(data: $data),
        );
    }

    /**
     * @return list<string>
     */
    private static function normalizeScopes(mixed $data): array
    {
        Assert::that($data)->isArray();
        /** @var array<int, mixed> $data */

        $scopes = [];
        foreach ($data as $scope) {
            Assert::that($scope)->string()->notBlank();
            /** @var string $scope */
            $scopes[] = $scope;
        }

        return $scopes;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private static function extractExtra(array $data): array
    {
        unset($data['scopes']);

        return $data;
    }
}
