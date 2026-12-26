<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Tests\Support;

use Apacheborys\KeycloakPhpClient\DTO\Response\Oidc\JwkDto;
use OpenSSLAsymmetricKey;
use PHPUnit\Framework\Assert;

final class JwtTestFactory
{
    private static ?OpenSSLAsymmetricKey $signingKey = null;
    private static ?JwkDto $signingJwk = null;

    /**
     * @param array<string, mixed> $payloadOverrides
     * @param array<string, mixed> $headerOverrides
     * @param list<string> $removedClaims
     */
    public static function buildSignedJwtToken(
        array $payloadOverrides = [],
        array $headerOverrides = [],
        array $removedClaims = [],
    ): string {
        self::initializeSigningKey();
        [$header, $encodedPayload] = explode('.', self::buildJwtToken(
            $payloadOverrides,
            array_replace(['kid' => 'test-key'], $headerOverrides),
        ));
        $decoded = base64_decode(strtr($encodedPayload, '-_', '+/'), true);
        Assert::assertIsString($decoded);
        $payload = json_decode($decoded, flags: JSON_THROW_ON_ERROR);
        Assert::assertInstanceOf(\stdClass::class, $payload);
        foreach ($removedClaims as $claim) {
            unset($payload->{$claim});
        }
        $input = $header . '.' . self::encode(json_encode($payload, JSON_THROW_ON_ERROR));
        Assert::assertNotNull(self::$signingKey);
        Assert::assertTrue(openssl_sign($input, $signature, self::$signingKey, OPENSSL_ALGO_SHA256));
        Assert::assertIsString($signature);

        return $input . '.' . self::encode($signature);
    }

    /**
     * A token signed with the given key and RS256, RS384 or RS512.
     *
     * @param array<string, mixed> $payloadOverrides
     */
    public static function buildTokenSignedWith(
        OpenSSLAsymmetricKey $key,
        string $algorithm,
        array $payloadOverrides = [],
    ): string {
        $digest = match ($algorithm) {
            'RS256' => OPENSSL_ALGO_SHA256,
            'RS384' => OPENSSL_ALGO_SHA384,
            'RS512' => OPENSSL_ALGO_SHA512,
            default => throw new \LogicException('Unsupported test algorithm ' . $algorithm),
        };
        $unsigned = self::buildJwtToken($payloadOverrides, ['kid' => 'test-key', 'alg' => $algorithm]);
        [$header, $payload] = explode('.', $unsigned);
        $input = $header . '.' . $payload;
        Assert::assertTrue(openssl_sign($input, $signature, $key, $digest));
        Assert::assertIsString($signature);

        return $input . '.' . self::encode($signature);
    }

    /**
     * A modulus-and-exponent JWK (no `x5c`) for the given key.
     */
    public static function jwkFor(OpenSSLAsymmetricKey $key): JwkDto
    {
        [$modulus, $exponent] = self::rsaModulusAndExponent($key);

        return new JwkDto(
            kty: 'RSA',
            kid: 'test-key',
            use: 'sig',
            alg: null,
            n: self::encode($modulus),
            e: self::encode($exponent),
        );
    }

    public static function signingJwk(): JwkDto
    {
        self::initializeSigningKey();
        Assert::assertInstanceOf(JwkDto::class, self::$signingJwk);

        return self::$signingJwk;
    }

    private static function initializeSigningKey(): void
    {
        if (self::$signingKey !== null) {
            return;
        }

        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        Assert::assertInstanceOf(OpenSSLAsymmetricKey::class, $key);
        // openssl_csr_new() takes the key by reference; a copy keeps $key typed.
        $csrKey = $key;
        $csr = openssl_csr_new(['commonName' => 'identity.example.test'], $csrKey, ['digest_alg' => 'sha256']);
        Assert::assertInstanceOf(\OpenSSLCertificateSigningRequest::class, $csr);
        $certificate = openssl_csr_sign($csr, null, $key, 1, ['digest_alg' => 'sha256']);
        Assert::assertNotFalse($certificate);
        Assert::assertTrue(openssl_x509_export($certificate, $pem));
        Assert::assertIsString($pem);
        $der = preg_replace('/-----BEGIN CERTIFICATE-----|-----END CERTIFICATE-----|\s+/', '', $pem);
        Assert::assertIsString($der);
        [$modulus, $exponent] = self::rsaModulusAndExponent($key);
        self::$signingJwk = new JwkDto(
            kty: 'RSA',
            kid: 'test-key',
            use: 'sig',
            alg: 'RS256',
            n: self::encode($modulus),
            e: self::encode($exponent),
            x5c: [$der],
        );
        self::$signingKey = $key;
    }

    /**
     * @return array{string, string} the raw big-endian modulus and exponent
     */
    public static function rsaModulusAndExponent(OpenSSLAsymmetricKey $key): array
    {
        $details = openssl_pkey_get_details($key);
        Assert::assertIsArray($details);
        $rsa = $details['rsa'] ?? null;
        Assert::assertIsArray($rsa);
        Assert::assertIsString($rsa['n'] ?? null);
        Assert::assertIsString($rsa['e'] ?? null);

        return [$rsa['n'], $rsa['e']];
    }

    private static function encode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    /**
     * @param array<string, mixed> $payloadOverrides
     * @param array<string, mixed> $headerOverrides
     */
    public static function buildJwtToken(array $payloadOverrides = [], array $headerOverrides = []): string
    {
        $header = array_replace(
            [
                'alg' => 'RS256',
                'typ' => 'JWT',
                'kid' => 'kid',
            ],
            $headerOverrides,
        );

        $payload = array_replace(
            [
                'exp' => time() + 3600,
                'iat' => time(),
                'jti' => 'f9b4b801-bb78-4167-be60-b42d453332e7',
                'iss' => 'http://localhost:8080/realms/master',
                'aud' => ['account'],
                'sub' => '92a372d5-c338-4e77-a1b3-08771241036e',
                'typ' => 'Bearer',
                'azp' => 'backend',
                'acr' => 1,
                'realm_access' => ['roles' => ['role']],
                'resource_access' => [
                    'backend' => ['roles' => ['role']],
                    'account' => ['roles' => ['role']],
                ],
                'scope' => 'email profile',
                'email_verified' => true,
                'clientHost' => '127.0.0.1',
                'preferred_username' => 'user@example.com',
                'clientAddress' => '127.0.0.1',
                'client_id' => 'backend',
            ],
            $payloadOverrides,
        );

        return self::base64UrlEncode($header) . '.' .
            self::base64UrlEncode($payload) . '.' .
            self::base64UrlEncode(['sig' => 'signature']);
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function base64UrlEncode(array $data): string
    {
        $json = json_encode($data, JSON_THROW_ON_ERROR);

        return rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    }
}
