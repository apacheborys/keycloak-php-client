<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Entity;

use Assert\Assert;
use DateTimeImmutable;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;

final readonly class JwtPayload
{
    /**
     * Claims that already have dedicated typed accessors on this entity.
     *
     * @var list<string>
     */
    private const array MAPPED_CLAIMS = [
        'exp',
        'iat',
        'jti',
        'iss',
        'aud',
        'sub',
        'typ',
        'azp',
        'acr',
        'realm_access',
        'resource_access',
        'scope',
        'email_verified',
        'clientHost',
        'preferred_username',
        'clientAddress',
        'client_id',
    ];

    public function __construct(
        /**
         * Expiration time (seconds since Unix epoch)
         */
        private DateTimeImmutable $exp,
        /**
         * Issued at (seconds since Unix epoch)
         */
        private DateTimeImmutable $iat,
        /**
         * JWT id: an opaque string (RFC 7519 §4.1.7). Keycloak 26.0 sends a UUID; later versions prefix it with
         * the grant type, e.g. "trrtcc:<uuid>".
         */
        private string $jti,
        /**
         * Issuer (who created and signed this token)
         */
        private string $iss,
        /**
         * Audience (who or what the token is intended for)
         *
         * @var string[]
         */
        private array $aud,
        /**
         * Subject (whom the token refers to)
         */
        private UuidInterface $sub,
        /**
         * Type of token
         */
        private string $typ,
        /**
         * Authorized party (the party to which this token was issued)
         */
        private string $azp,
        /**
         * Authentication context class
         */
        private int $acr,
        /**
         * @var array{roles: list<string>}
         */
        private array $realmAccess,
        /**
         * Client roles by client id; Keycloak always includes `account`.
         *
         * @var array<string, array{roles: list<string>}>
         */
        private array $resourceAccess,
        private string $scope,
        private bool $emailVerified,
        private string $clientHost,
        private string $preferredUsername,
        private string $clientAddress,
        private string $clientId,
        /**
         * Raw claims as they were decoded from JWT payload.
         *
         * @var array<string, mixed>
         */
        private array $claims = [],
    ) {
        foreach (array_keys($this->claims) as $name) {
            Assert::that($name, 'Claim names must be non-empty strings.')->string()->notBlank();
        }
    }

    public function getExp(): DateTimeImmutable
    {
        return $this->exp;
    }

    public function getIat(): DateTimeImmutable
    {
        return $this->iat;
    }

    public function getJti(): string
    {
        return $this->jti;
    }

    public function getIss(): string
    {
        return $this->iss;
    }

    /**
     * @return string[]
     */
    public function getAud(): array
    {
        return $this->aud;
    }

    public function getSub(): UuidInterface
    {
        return $this->sub;
    }

    public function getTyp(): string
    {
        return $this->typ;
    }

    public function getAzp(): string
    {
        return $this->azp;
    }

    public function getAcr(): int
    {
        return $this->acr;
    }

    /**
     * @return array{roles: list<string>}
     */
    public function getRealmAccess(): array
    {
        return $this->realmAccess;
    }

    /**
     * @return array<string, array{roles: list<string>}>
     */
    public function getResourceAccess(): array
    {
        return $this->resourceAccess;
    }

    public function getScope(): string
    {
        return $this->scope;
    }

    public function isEmailVerified(): bool
    {
        return $this->emailVerified;
    }

    public function getClientHost(): string
    {
        return $this->clientHost;
    }

    public function getPreferredUsername(): string
    {
        return $this->preferredUsername;
    }

    public function getClientAddress(): string
    {
        return $this->clientAddress;
    }

    public function getClientId(): string
    {
        return $this->clientId;
    }

    public function hasClaim(string $key): bool
    {
        return array_key_exists($key, $this->claims);
    }

    public function getClaim(string $key): mixed
    {
        return $this->claims[$key] ?? null;
    }

    /**
     * @return array<string, mixed>
     */
    public function getClaims(): array
    {
        return $this->claims;
    }

    /**
     * Claims that do not yet have dedicated typed getters on this entity.
     *
     * @return array<string, mixed>
     */
    public function getAdditionalClaims(): array
    {
        return array_diff_key(
            $this->claims,
            array_flip(self::MAPPED_CLAIMS),
        );
    }

    /**
     * @param array<mixed> $data decoded payload of a token whose signature is not checked yet
     */
    public static function fromArray(array $data): self
    {
        // Every assertion names its claim (the exception's property path), so a rejected token says which claim
        // was missing or malformed.
        $exp = self::claim($data, 'exp');
        Assert::that($exp, null, 'exp')->integer()->notEmpty();
        $iat = self::claim($data, 'iat');
        Assert::that($iat, null, 'iat')->integer()->notEmpty();
        $jti = self::claim($data, 'jti');
        Assert::that($jti, null, 'jti')->string()->notBlank();
        $iss = self::claim($data, 'iss');
        Assert::that($iss, null, 'iss')->string()->url();
        $sub = self::claim($data, 'sub');
        Assert::that($sub, null, 'sub')->string();
        Assert::that(Uuid::isValid($sub), 'The sub claim must be a UUID.', 'sub')->true();
        $typ = self::claim($data, 'typ');
        Assert::that($typ, null, 'typ')->string()->notBlank();
        $azp = self::claim($data, 'azp');
        Assert::that($azp, null, 'azp')->string()->notBlank();
        $acr = self::claim($data, 'acr');
        Assert::that($acr, null, 'acr')->numeric();
        // Keycloak leaves out realm_access and resource_access when the user holds no such roles (a realm can
        // remove its default roles): a missing claim means no roles. Nothing here needs the `account` client.
        $resourceAccess = $data['resource_access'] ?? [];
        Assert::that($resourceAccess, null, 'resource_access')->isArray();
        $scope = self::claim($data, 'scope');
        Assert::that($scope, null, 'scope')->string();
        $emailVerified = self::claim($data, 'email_verified');
        Assert::that($emailVerified, null, 'email_verified')->boolean();
        $preferredUsername = self::claim($data, 'preferred_username');
        Assert::that($preferredUsername, null, 'preferred_username')->string()->notBlank();
        $clientHost = $data['clientHost'] ?? '';
        Assert::that($clientHost, null, 'clientHost')->string();
        $clientAddress = $data['clientAddress'] ?? '';
        Assert::that($clientAddress, null, 'clientAddress')->string();
        $clientId = $data['client_id'] ?? '';
        Assert::that($clientId, null, 'client_id')->string();

        /** @var array<string, mixed> $claims the constructor checks the names */
        $claims = $data;

        $clients = [];
        foreach ($resourceAccess as $client => $access) {
            Assert::that($client, null, 'resource_access')->string()->notBlank();
            $clients[$client] = self::roles($access, 'resource_access.' . $client);
        }

        return new self(
            exp: new DateTimeImmutable(datetime: '@' . $exp),
            iat: new DateTimeImmutable(datetime: '@' . $iat),
            jti: $jti,
            iss: $iss,
            aud: self::normalizeAudience(self::claim($data, 'aud')),
            sub: Uuid::fromString(uuid: $sub),
            typ: $typ,
            azp: $azp,
            acr: (int) $acr,
            realmAccess: self::roles($data['realm_access'] ?? ['roles' => []], 'realm_access'),
            resourceAccess: $clients,
            scope: $scope,
            emailVerified: $emailVerified,
            clientHost: $clientHost,
            preferredUsername: $preferredUsername,
            clientAddress: $clientAddress,
            clientId: $clientId,
            claims: $claims,
        );
    }

    /**
     * @param array<mixed> $data
     */
    private static function claim(array $data, string $name): mixed
    {
        Assert::that($data, sprintf('The required claim "%s" is missing.', $name), $name)->keyExists($name);

        return $data[$name];
    }

    /**
     * @return array{roles: list<string>}
     */
    private static function roles(mixed $access, string $claim): array
    {
        Assert::that($access, null, $claim)->isArray()->keyExists('roles');
        Assert::that($access['roles'], null, $claim . '.roles')->isArray();

        $roles = [];
        foreach ($access['roles'] as $role) {
            Assert::that($role, null, $claim . '.roles')->string();
            $roles[] = $role;
        }

        return ['roles' => $roles];
    }

    /**
     * @return list<string>
     */
    private static function normalizeAudience(mixed $data): array
    {
        if (is_string($data)) {
            Assert::that($data, null, 'aud')->notBlank();
            return [$data];
        }

        Assert::that($data, null, 'aud')->isArray()->notEmpty();
        Assert::that(array_is_list($data), 'The aud claim must be a string or a list of strings.', 'aud')->true();
        $values = [];
        foreach ($data as $value) {
            Assert::that($value, null, 'aud')->string()->notBlank();
            $values[] = $value;
        }

        return $values;
    }
}
