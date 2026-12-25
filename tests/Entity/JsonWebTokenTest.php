<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Tests\Entity;

use Apacheborys\KeycloakPhpClient\Entity\JsonWebToken;
use Apacheborys\KeycloakPhpClient\Tests\Support\JwtTestFactory;
use Assert\InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class JsonWebTokenTest extends TestCase
{
    public function testSplitsTheTokenIntoHeaderPayloadAndSignature(): void
    {
        $raw = JwtTestFactory::buildSignedJwtToken();
        [, , $signature] = explode('.', $raw);

        $token = JsonWebToken::fromRawToken($raw);

        self::assertSame($raw, $token->getRawToken());
        self::assertSame('RS256', $token->getHeader()->getAlg());
        self::assertSame('test-key', $token->getHeader()->getKid());
        self::assertSame('http://localhost:8080/realms/master', $token->getPayload()->getIss());
        self::assertSame($signature, $token->getSignature());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function malformedTokens(): iterable
    {
        [$header, $payload, $signature] = explode('.', JwtTestFactory::buildJwtToken());
        $encode = static fn(string $json): string => rtrim(strtr(base64_encode($json), '+/', '-_'), '=');

        yield 'empty' => ['', 'A JWT has three dot-separated parts.'];
        yield 'two parts' => [$header . '.' . $payload, 'A JWT has three dot-separated parts.'];
        yield 'four parts' => [
            $header . '.' . $payload . '.' . $signature . '.x',
            'A JWT has three dot-separated parts.',
        ];
        yield 'header is not base64url' => ['*.' . $payload . '.' . $signature, 'A JWT part is not base64url.'];
        yield 'payload is not base64url' => [$header . '.*.' . $signature, 'A JWT part is not base64url.'];
        yield 'header is a JSON string' => [
            $encode('"RS256"') . '.' . $payload . '.' . $signature,
            'The JWT header is not a JSON object.',
        ];
        yield 'payload is a JSON number' => [
            $header . '.' . $encode('42') . '.' . $signature,
            'The JWT payload is not a JSON object.',
        ];
    }

    #[DataProvider('malformedTokens')]
    public function testRejectsAMalformedToken(string $raw, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs($message);

        JsonWebToken::fromRawToken($raw);
    }
}
