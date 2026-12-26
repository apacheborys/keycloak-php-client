<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Tests\DTO;

use Apacheborys\KeycloakPhpClient\DTO\PasswordDto;
use Apacheborys\KeycloakPhpClient\ValueObject\HashAlgorithm;
use Assert\InvalidArgumentException as AssertionFailed;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PasswordDtoTest extends TestCase
{
    private const string ARGON2ID = '$argon2id$v=19$m=1024,t=1,p=1$WTF5UE5tZ2dVMFlMdlQuNw$bd1zhtywNxoLr7fX/h77A7x1NtoMBhnEohyZ+k0P/Q4';
    private const string ARGON2I = '$argon2i$v=19$m=1024,t=1,p=1$WFVqeWFFYndKZURNb28zRw$RqGdQX7k9+QkLrV+aQAYBJOhbYNSvrnE5c53zhZX124';
    private const string BCRYPT = '$2y$04$MBoTsna5DQOpC6EFVO70ueTbGaV3x.UG/KHZRBCk7.V4e21YyW4MO';

    public function testPlainPasswordOnlyIsAccepted(): void
    {
        $dto = new PasswordDto(plainPassword: 'secret');

        self::assertSame('secret', $dto->getPlainPassword());
        self::assertNull($dto->getHashedPassword());
        self::assertNull($dto->getHashAlgorithm());
        self::assertSame([], $dto->getHashParameters());
    }

    public function testHashWithoutIterationsAndSaltIsAccepted(): void
    {
        $dto = new PasswordDto(hashedPassword: self::BCRYPT, hashAlgorithm: HashAlgorithm::PHP_BCRYPT);

        self::assertSame(HashAlgorithm::PHP_BCRYPT, $dto->getHashAlgorithm());
        self::assertNull($dto->getHashIterations());
        self::assertNull($dto->getHashSalt());
    }

    public function testNeitherPasswordNorHashThrows(): void
    {
        $this->expectException(AssertionFailed::class);

        new PasswordDto(hashedPassword: 'hash');
    }

    public function testEmptyHashThrows(): void
    {
        $this->expectException(AssertionFailed::class);

        new PasswordDto(hashedPassword: '', hashAlgorithm: HashAlgorithm::MD5);
    }

    /**
     * @return iterable<string, array{string, bool, HashAlgorithm, int, array<string, string>}>
     */
    public static function phpHashes(): iterable
    {
        yield 'argon2id' => [self::ARGON2ID, false, HashAlgorithm::PHP_ARGON2, 1, []];
        yield 'argon2i' => [self::ARGON2I, false, HashAlgorithm::PHP_ARGON2, 1, []];
        yield 'argon2id ignores the Symfony flag' => [self::ARGON2ID, true, HashAlgorithm::PHP_ARGON2, 1, []];
        yield 'bcrypt $2y$' => [self::BCRYPT, false, HashAlgorithm::PHP_BCRYPT, 4, []];
        yield 'bcrypt $2a$' => ['$2a$' . substr(self::BCRYPT, 4), false, HashAlgorithm::PHP_BCRYPT, 4, []];
        yield 'bcrypt $2b$ from Symfony' => [
            '$2b$' . substr(self::BCRYPT, 4), true, HashAlgorithm::PHP_BCRYPT, 4, ['prehash' => 'symfony-sha512'],
        ];
    }

    /**
     * @param array<string, string> $parameters
     */
    #[DataProvider('phpHashes')]
    public function testFromPhpHashDetectsTheAlgorithm(
        string $hash,
        bool $symfony,
        HashAlgorithm $algorithm,
        int $iterations,
        array $parameters,
    ): void {
        $dto = PasswordDto::fromPhpHash($hash, symfonyPrehash: $symfony);

        self::assertSame($hash, $dto->getHashedPassword());
        self::assertSame($algorithm, $dto->getHashAlgorithm());
        self::assertSame($iterations, $dto->getHashIterations());
        self::assertNull($dto->getHashSalt());
        self::assertSame($parameters, $dto->getHashParameters());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notPhpHashes(): iterable
    {
        yield 'argon2d' => [str_replace('argon2id', 'argon2d', self::ARGON2ID)];
        yield 'bcrypt $2x$' => ['$2x$' . substr(self::BCRYPT, 4)];
        yield 'bcrypt truncated' => [substr(self::BCRYPT, 0, -1)];
        yield 'md5' => ['9cc2ae8a1ba7a93da39b46fc1019c481'];
        yield 'empty' => [''];
        yield 'trailing newline' => [self::BCRYPT . "\n"];
    }

    #[DataProvider('notPhpHashes')]
    public function testFromPhpHashRejectsOtherStrings(string $hash): void
    {
        $this->expectException(\InvalidArgumentException::class);

        PasswordDto::fromPhpHash($hash);
    }

    public function testSymfonyMessageDigestDefaultsMatchSymfony(): void
    {
        $dto = PasswordDto::symfonyMessageDigest('uMpd6NlMNM9isgxSIPKpL6qHAK2sXLRt2uCoq/klxxQP0j2eqcp10hfHqeQUHZ2qtcZ+4rS2YtJ5NPHSDvPQIA==', 'p3pp3r-S4lt');

        self::assertSame(HashAlgorithm::SYMFONY_MESSAGE_DIGEST, $dto->getHashAlgorithm());
        self::assertSame(5000, $dto->getHashIterations());
        self::assertSame('p3pp3r-S4lt', $dto->getHashSalt());
        self::assertSame(
            ['hashAlgorithm' => 'sha512', 'iterations' => 5000, 'encoding' => 'base64'],
            $dto->getHashParameters(),
        );
    }

    public function testFromPhpHashAddsNoPrehashMarkerByDefault(): void
    {
        self::assertSame([], PasswordDto::fromPhpHash(self::BCRYPT)->getHashParameters());
    }

    /**
     * @return iterable<string, array{callable(): PasswordDto, string}>
     */
    public static function invalidSymfonyHashes(): iterable
    {
        $digest = 'Unsupported message digest algorithm.';
        $iterations = 'Iterations must be at least 1.';
        $base64 = 'The hash is not base64.';
        $hex = 'The hash is not hex.';
        $keyLength = 'Key length must be 1 to 512 bytes.';
        $md5 = 'An MD5 hash is 32 hex characters.';

        yield 'digest: unknown algorithm' => [static fn(): PasswordDto => PasswordDto::symfonyMessageDigest('YQ==', null, algorithm: 'whirlpool'), $digest];
        yield 'digest: zero iterations' => [static fn(): PasswordDto => PasswordDto::symfonyMessageDigest('YQ==', null, iterations: 0), $iterations];
        yield 'digest: brace in salt' => [
            static fn(): PasswordDto => PasswordDto::symfonyMessageDigest('YQ==', 'a{b'),
            'A salt must not contain braces (Symfony rejects them too).',
        ];
        yield 'digest: not base64' => [static fn(): PasswordDto => PasswordDto::symfonyMessageDigest('not base64!', null), $base64];
        yield 'digest: not hex' => [static fn(): PasswordDto => PasswordDto::symfonyMessageDigest('abc', null, base64: false), $hex];
        yield 'digest: empty' => [static fn(): PasswordDto => PasswordDto::symfonyMessageDigest('', null), $base64];
        yield 'pbkdf2: md5 is not offered by Symfony' => [
            static fn(): PasswordDto => PasswordDto::symfonyPbkdf2('YQ==', null, algorithm: 'md5'),
            'Unsupported PBKDF2 algorithm.',
        ];
        yield 'pbkdf2: key length 0' => [static fn(): PasswordDto => PasswordDto::symfonyPbkdf2('YQ==', null, keyLength: 0), $keyLength];
        yield 'pbkdf2: key length 513' => [static fn(): PasswordDto => PasswordDto::symfonyPbkdf2('YQ==', null, keyLength: 513), $keyLength];
        yield 'pbkdf2: zero iterations' => [static fn(): PasswordDto => PasswordDto::symfonyPbkdf2('YQ==', null, iterations: 0), $iterations];
        yield 'pbkdf2: not base64' => [static fn(): PasswordDto => PasswordDto::symfonyPbkdf2('not base64!', null), $base64];
        yield 'pbkdf2: not hex' => [static fn(): PasswordDto => PasswordDto::symfonyPbkdf2('abc', null, base64: false), $hex];
        yield 'md5: 31 characters' => [static fn(): PasswordDto => PasswordDto::md5('9cc2ae8a1ba7a93da39b46fc1019c48'), $md5];
        yield 'md5: not hex' => [static fn(): PasswordDto => PasswordDto::md5('zcc2ae8a1ba7a93da39b46fc1019c481'), $md5];
    }

    /**
     * @param callable(): PasswordDto $build
     */
    #[DataProvider('invalidSymfonyHashes')]
    public function testNamedConstructorsRejectMalformedInput(callable $build, string $message): void
    {
        $this->expectException(AssertionFailed::class);
        $this->expectExceptionMessageIs($message);

        $build();
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function pbkdf2Bounds(): iterable
    {
        yield 'one iteration, one byte' => [1, 1];
        yield 'longest key' => [1000, 512];
    }

    #[DataProvider('pbkdf2Bounds')]
    public function testSymfonyPbkdf2AcceptsTheBounds(int $iterations, int $keyLength): void
    {
        $dto = PasswordDto::symfonyPbkdf2('YQ==', 's', iterations: $iterations, keyLength: $keyLength);

        self::assertSame($iterations, $dto->getHashIterations());
        self::assertSame($keyLength, $dto->getHashParameters()['keyLength'] ?? null);
    }
}
