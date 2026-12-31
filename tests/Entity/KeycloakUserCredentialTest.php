<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Tests\Entity;

use Apacheborys\KeycloakPhpClient\Entity\KeycloakUserCredential;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class KeycloakUserCredentialTest extends TestCase
{
    public function testReadsThePasswordAlgorithmFromTheCredentialData(): void
    {
        $credential = KeycloakUserCredential::fromArray([
            'id' => 'c1',
            'type' => 'password',
            'createdDate' => 1_798_700_000_000,
            'credentialData' => '{"hashIterations":-1,"algorithm":"php-bcrypt","additionalParameters":{}}',
        ]);

        self::assertSame('c1', $credential->getId());
        self::assertTrue($credential->isPassword());
        self::assertSame('php-bcrypt', $credential->getAlgorithm());
        self::assertSame(1_798_700_000_000, $credential->getCreatedDate());
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function noAlgorithm(): iterable
    {
        yield 'missing' => [null];
        yield 'empty' => [''];
        yield 'not JSON' => ['{"algorithm":'];
        yield 'not an object' => ['"argon2"'];
        yield 'no algorithm' => ['{"hashIterations":5}'];
        yield 'blank algorithm' => ['{"algorithm":""}'];
    }

    #[DataProvider('noAlgorithm')]
    public function testHasNoAlgorithmWhenKeycloakDoesNotSayOne(mixed $credentialData): void
    {
        $credential = KeycloakUserCredential::fromArray([
            'id' => 'c2',
            'type' => 'otp',
            'credentialData' => $credentialData,
        ]);

        self::assertFalse($credential->isPassword());
        self::assertNull($credential->getAlgorithm());
        self::assertNull($credential->getCreatedDate());
    }

    public function testRefusesAnEntryWithoutAType(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        KeycloakUserCredential::fromArray(['id' => 'c3']);
    }
}
