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
        foreach ($this->claims as $key => $value) {
            Assert::that($key)->string()->notBlank();
            $_ = $value;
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
        Assert::that($data)->keyExists('exp');
        Assert::that($data['exp'])->notEmpty()->integer();
        $exp = new DateTimeImmutable(datetime: '@' . $data['exp']);

        Assert::that($data)->keyExists('iat');
        Assert::that($data['iat'])->notEmpty()->integer();
        $iat = new DateTimeImmutable(datetime: '@' . $data['iat']);

        Assert::that($data)->keyExists('jti');
        Assert::that($data['jti'])->string()->notBlank();
        $jti = $data['jti'];

        Assert::that($data)->keyExists('iss');
        Assert::that($data['iss'])->string()->notEmpty()->url();
        $iss = $data['iss'];

        Assert::that($data)->keyExists('aud');
        $aud = self::normalizeAudience($data['aud']);

        Assert::that($data)->keyExists('sub');
        Assert::that($data['sub'])->string();
        Assert::that(Uuid::isValid($data['sub']))->true();
        $sub = Uuid::fromString(uuid: $data['sub']);

        Assert::that($data)->keyExists('typ');
        Assert::that($data['typ'])->string()->notEmpty();
        $typ = $data['typ'];

        Assert::that($data)->keyExists('azp');
        Assert::that($data['azp'])->string()->notEmpty();
        $azp = $data['azp'];

        Assert::that($data)->keyExists('acr');
        Assert::that($data['acr'])->numeric()->notEmpty();
        $acr = (int) $data['acr'];

        Assert::that($data)->keyExists('realm_access');
        $realmAccess = self::roles($data['realm_access']);

        Assert::that($data)->keyExists('resource_access');
        Assert::that($data['resource_access'])->isArray()->keyExists('account');
        $resourceAccess = [];
        foreach ($data['resource_access'] as $client => $access) {
            Assert::that($client)->string()->notBlank();
            $resourceAccess[$client] = self::roles($access);
        }

        Assert::that($data)->keyExists('scope');
        Assert::that($data['scope'])->string();
        $scope = $data['scope'];

        Assert::that($data)->keyExists('email_verified');
        Assert::that($data['email_verified'])->boolean();
        $emailVerified = $data['email_verified'];

        $clientHost = $data['clientHost'] ?? '';
        Assert::that($clientHost)->string();

        Assert::that($data)->keyExists('preferred_username');
        Assert::that($data['preferred_username'])->string()->notBlank();
        $preferredUsername = $data['preferred_username'];

        $clientAddress = $data['clientAddress'] ?? '';
        Assert::that($clientAddress)->string();

        $clientId = $data['client_id'] ?? '';
        Assert::that($clientId)->string();

        $claims = [];
        foreach ($data as $name => $value) {
            Assert::that($name)->string()->notBlank();
            $claims[$name] = $value;
        }

        return new self(
            exp: $exp,
            iat: $iat,
            jti: $jti,
            iss: $iss,
            aud: $aud,
            sub: $sub,
            typ: $typ,
            azp: $azp,
            acr: $acr,
            realmAccess: $realmAccess,
            resourceAccess: $resourceAccess,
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
     * @return array{roles: list<string>}
     */
    private static function roles(mixed $access): array
    {
        Assert::that($access)->isArray()->keyExists('roles');
        Assert::that($access['roles'])->isArray();

        $roles = [];
        foreach ($access['roles'] as $role) {
            Assert::that($role)->string();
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
            Assert::that($data)->notEmpty();
            return [$data];
        }

        Assert::that($data)->isArray()->notEmpty();
        Assert::that(array_is_list($data))->true();
        $values = [];
        foreach ($data as $value) {
            Assert::that($value)->string()->notEmpty();
            $values[] = $value;
        }

        return $values;
    }
}
