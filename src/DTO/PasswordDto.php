<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\DTO;

use Apacheborys\KeycloakPhpClient\ValueObject\HashAlgorithm;
use Assert\Assert;

/**
 * A plain password, or an existing hash to import (keycloak-cluster ADR 0011). Prefer the named constructors for
 * hashes: they choose the algorithm id and reject a malformed hash here rather than at the user's first login.
 */
final readonly class PasswordDto
{
    private const array MESSAGE_DIGEST_ALGORITHMS = ['md5', 'sha1', 'sha256', 'sha384', 'sha512'];
    private const array PBKDF2_ALGORITHMS = ['sha1', 'sha256', 'sha384', 'sha512'];
    private const string PHC_ARGON2
        = '/^\$argon2(?:i|id)\$(?:v=\d+\$)?m=\d+,t=(\d+),p=\d+\$[A-Za-z0-9+\/]+\$[A-Za-z0-9+\/]+$/D';
    private const string BCRYPT = '/^\$2[aby]\$(\d{2})\$[.\/A-Za-z0-9]{53}$/D';

    private ?string $plainPassword;

    private ?string $hashedPassword;

    private ?HashAlgorithm $hashAlgorithm;

    /**
     * @param array<string, string|int> $hashParameters Keycloak `credentialData.additionalParameters`
     */
    public function __construct(
        ?string $plainPassword = null,
        ?string $hashedPassword = null,
        ?HashAlgorithm $hashAlgorithm = null,
        private ?int $hashIterations = null,
        private ?string $hashSalt = null,
        private array $hashParameters = [],
    ) {
        $atLeastOneShouldBeSetted = is_string($plainPassword)
            || (is_string($hashedPassword) && $hashedPassword !== '' && $hashAlgorithm !== null);

        Assert::that($atLeastOneShouldBeSetted)
            ->true('Either a plain password or a hash with its algorithm is required.');

        $this->plainPassword = $plainPassword;
        $this->hashedPassword = $hashedPassword;
        $this->hashAlgorithm = $hashAlgorithm;
    }

    /**
     * A hash from PHP's password_hash() or Symfony's native, sodium, auto, bcrypt or argon2 hashers.
     *
     * @param bool $symfonyPrehash true when Symfony made the hash: Symfony pre-hashes bcrypt passwords longer than
     *                             72 bytes or containing a NUL byte
     */
    public static function fromPhpHash(string $hash, bool $symfonyPrehash = false): self
    {
        if (preg_match(self::PHC_ARGON2, $hash, $m) === 1) {
            return new self(
                hashedPassword: $hash,
                hashAlgorithm: HashAlgorithm::PHP_ARGON2,
                hashIterations: (int) $m[1],
            );
        }
        if (preg_match(self::BCRYPT, $hash, $m) === 1) {
            return new self(
                hashedPassword: $hash,
                hashAlgorithm: HashAlgorithm::PHP_BCRYPT,
                hashIterations: (int) $m[1],
                hashParameters: $symfonyPrehash ? ['prehash' => 'symfony-sha512'] : [],
            );
        }

        throw new \InvalidArgumentException('Not a PHP argon2i/argon2id or bcrypt hash.');
    }

    /**
     * A hash from Symfony's MessageDigestPasswordHasher; the arguments mirror its constructor and the user's salt.
     */
    public static function symfonyMessageDigest(
        string $hash,
        ?string $salt,
        string $algorithm = 'sha512',
        int $iterations = 5000,
        bool $base64 = true,
    ): self {
        Assert::that($algorithm)->inArray(self::MESSAGE_DIGEST_ALGORITHMS, 'Unsupported message digest algorithm.');
        Assert::that($iterations)->min(1, 'Iterations must be at least 1.');
        self::assertEncoded($hash, $base64);
        Assert::that(str_contains((string) $salt, '{') || str_contains((string) $salt, '}'))
            ->false('A salt must not contain braces (Symfony rejects them too).');

        return new self(
            hashedPassword: $hash,
            hashAlgorithm: HashAlgorithm::SYMFONY_MESSAGE_DIGEST,
            hashIterations: $iterations,
            hashSalt: $salt,
            hashParameters: [
                'hashAlgorithm' => $algorithm,
                'iterations' => $iterations,
                'encoding' => $base64 ? 'base64' : 'hex',
            ],
        );
    }

    /**
     * A hash from Symfony's Pbkdf2PasswordHasher; the arguments mirror its constructor and the user's salt.
     */
    public static function symfonyPbkdf2(
        string $hash,
        ?string $salt,
        string $algorithm = 'sha512',
        int $iterations = 1000,
        int $keyLength = 40,
        bool $base64 = true,
    ): self {
        Assert::that($algorithm)->inArray(self::PBKDF2_ALGORITHMS, 'Unsupported PBKDF2 algorithm.');
        Assert::that($iterations)->min(1, 'Iterations must be at least 1.');
        Assert::that($keyLength)->between(1, 512, 'Key length must be 1 to 512 bytes.');
        self::assertEncoded($hash, $base64);

        return new self(
            hashedPassword: $hash,
            hashAlgorithm: HashAlgorithm::SYMFONY_PBKDF2,
            hashIterations: $iterations,
            hashSalt: $salt,
            hashParameters: [
                'hashAlgorithm' => $algorithm,
                'iterations' => $iterations,
                'keyLength' => $keyLength,
                'encoding' => $base64 ? 'base64' : 'hex',
            ],
        );
    }

    /** 32 hex characters of unsalted MD5. */
    public static function md5(string $hash): self
    {
        Assert::that($hash)->regex('/^[0-9a-fA-F]{32}$/D', 'An MD5 hash is 32 hex characters.');

        return new self(hashedPassword: $hash, hashAlgorithm: HashAlgorithm::MD5, hashIterations: 1);
    }

    public function getPlainPassword(): ?string
    {
        return $this->plainPassword;
    }

    public function getHashedPassword(): ?string
    {
        return $this->hashedPassword;
    }

    public function getHashAlgorithm(): ?HashAlgorithm
    {
        return $this->hashAlgorithm;
    }

    public function getHashIterations(): ?int
    {
        return $this->hashIterations;
    }

    public function getHashSalt(): ?string
    {
        return $this->hashSalt;
    }

    /** @return array<string, string|int> */
    public function getHashParameters(): array
    {
        return $this->hashParameters;
    }

    private static function assertEncoded(string $hash, bool $base64): void
    {
        $valid = $base64
            ? $hash !== '' && base64_decode($hash, true) !== false
            : $hash !== '' && strlen($hash) % 2 === 0 && ctype_xdigit($hash);

        Assert::that($valid)->true($base64 ? 'The hash is not base64.' : 'The hash is not hex.');
    }
}
