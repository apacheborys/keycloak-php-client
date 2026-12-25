<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Tests\DTO\Response\Oidc;

use Apacheborys\KeycloakPhpClient\DTO\Response\Oidc\JwkDto;
use Apacheborys\KeycloakPhpClient\DTO\Response\Oidc\JwksDto;
use PHPUnit\Framework\TestCase;

final class JwksDtoTest extends TestCase
{
    public function testFromArrayAndFindSigningKey(): void
    {
        $dto = JwksDto::fromArray(['keys' => [self::key('kid-1')]]);

        self::assertCount(1, $dto->getKeys());
        self::assertInstanceOf(JwkDto::class, $dto->findSigningKey('kid-1', 'RS256'));
        self::assertNull($dto->findSigningKey('missing', 'RS256'));
    }

    public function testEncryptionKeysAndAlgorithmMismatchesAreNeverSelected(): void
    {
        $dto = JwksDto::fromArray([
            'keys' => [
                self::key('enc', ['use' => 'enc', 'alg' => 'RSA-OAEP']),
                self::key('rs512', ['alg' => 'RS512']),
            ],
        ]);

        self::assertNull($dto->findSigningKey('enc', 'RS256'));
        self::assertNull($dto->findSigningKey('enc', 'RSA-OAEP'), 'use enc is never a signing key');
        self::assertNull($dto->findSigningKey('rs512', 'RS256'));
        self::assertNotNull($dto->findSigningKey('rs512', 'RS512'));
    }

    public function testKeysWithoutUseOrAlgAreAcceptedForAnyRsaAlgorithm(): void
    {
        $key = self::key('bare');
        unset($key['use'], $key['alg'], $key['x5c']);
        $dto = JwksDto::fromArray(['keys' => [$key]]);

        self::assertNotNull($dto->findSigningKey('bare', 'RS384'));
        self::assertSame(
            ['kty' => 'RSA', 'kid' => 'bare', 'n' => 'modulus', 'e' => 'AQAB', 'x5c' => []],
            $dto->getKeys()[0]->toArray(),
        );
    }

    public function testUnusableEntriesAreSkippedInsteadOfFailingTheSet(): void
    {
        $withoutModulus = self::key('no-n');
        unset($withoutModulus['n']);

        $dto = JwksDto::fromArray([
            'keys' => [
                [
                    'kty' => 'EC',
                    'kid' => 'ec',
                    'use' => 'sig',
                    'alg' => 'ES256',
                    'crv' => 'P-256',
                    'x' => 'x',
                    'y' => 'y',
                ],
                ['kty' => 'oct', 'kid' => 'hmac', 'k' => 'secret'],
                $withoutModulus,
                'not-a-key',
                self::key('good'),
            ],
        ]);

        self::assertSame(['good'], array_map(static fn(JwkDto $key): string => $key->getKid(), $dto->getKeys()));
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function key(string $kid, array $overrides = []): array
    {
        return array_replace([
            'kty' => 'RSA',
            'kid' => $kid,
            'use' => 'sig',
            'alg' => 'RS256',
            'n' => 'modulus',
            'e' => 'AQAB',
            'x5c' => ['certificate'],
        ], $overrides);
    }

    public function testToArray(): void
    {
        $dto = new JwksDto(
            keys: [
                new JwkDto(
                    kty: 'RSA',
                    kid: 'kid-1',
                    use: 'sig',
                    alg: 'RS256',
                    n: 'modulus',
                    e: 'AQAB',
                    x5c: ['certificate'],
                ),
            ],
        );

        self::assertSame(
            [
                'keys' => [
                    [
                        'kty' => 'RSA',
                        'kid' => 'kid-1',
                        'use' => 'sig',
                        'alg' => 'RS256',
                        'n' => 'modulus',
                        'e' => 'AQAB',
                        'x5c' => ['certificate'],
                    ],
                ],
            ],
            $dto->toArray(),
        );
    }
}
