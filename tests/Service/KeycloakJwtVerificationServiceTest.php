<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Tests\Service;

use Apacheborys\KeycloakPhpClient\DTO\Response\Oidc\JwkDto;
use Apacheborys\KeycloakPhpClient\DTO\Response\Oidc\OpenIdConfigurationDto;
use Apacheborys\KeycloakPhpClient\Http\Test\TestKeycloakHttpClient;
use Apacheborys\KeycloakPhpClient\Service\KeycloakJwtAcceptanceServiceInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakJwtVerificationService;
use Apacheborys\KeycloakPhpClient\Tests\Support\Clock\MutableClock;
use Apacheborys\KeycloakPhpClient\Tests\Support\JwtTestFactory;
use Apacheborys\KeycloakPhpClient\Tests\Support\Log\CollectingLogger;
use OpenSSLAsymmetricKey;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class KeycloakJwtVerificationServiceTest extends TestCase
{
    private const string ISSUER = 'http://localhost:8080/realms/master';

    public function testLowLevelContractVerifiesTokenWithoutApplicationAllowlists(): void
    {
        $http = $this->configuredHttpClient();
        $verifier = new KeycloakJwtVerificationService($http);

        self::assertNotContains(KeycloakJwtAcceptanceServiceInterface::class, class_implements($verifier));
        self::assertTrue($verifier->verifyJwt(JwtTestFactory::buildSignedJwtToken(
            payloadOverrides: ['aud' => 'account', 'azp' => 'orders-api'],
        )));
        self::assertSame(['getOpenIdConfiguration', 'findSigningKey'], array_column($http->getCalls(), 'method'));
    }

    public function testRejectsDiscoveryIssuerMismatchBeforeFetchingItsKey(): void
    {
        $http = new TestKeycloakHttpClient();
        $http->queueResult('getOpenIdConfiguration', new OpenIdConfigurationDto(
            issuer: 'https://another.example.test/realms/master',
            jwksUri: self::ISSUER . '/protocol/openid-connect/certs',
        ));

        self::assertFalse(new KeycloakJwtVerificationService($http)->verifyJwt(JwtTestFactory::buildSignedJwtToken()));
        self::assertSame(['getOpenIdConfiguration'], array_column($http->getCalls(), 'method'));
    }

    /** @param array<string, int> $claims */
    #[DataProvider('invalidTemporalClaims')]
    public function testRejectsExpiredOrFutureIssuedTokensBeforeHttp(array $claims): void
    {
        $http = new TestKeycloakHttpClient();

        self::assertFalse(new KeycloakJwtVerificationService($http)->verifyJwt(
            JwtTestFactory::buildSignedJwtToken(payloadOverrides: $claims),
        ));
        self::assertSame([], $http->getCalls());
    }

    /** @return iterable<string, array{array<string, int>}> */
    public static function invalidTemporalClaims(): iterable
    {
        yield 'expired' => [['exp' => time() - 3600]];
        yield 'issued outside future clock skew' => [['iat' => time() + 3600]];
    }

    public function testRejectsInvalidSignature(): void
    {
        $http = $this->configuredHttpClient();
        [$header, $payload] = explode('.', JwtTestFactory::buildSignedJwtToken());
        $signature = rtrim(strtr(base64_encode('invalid-signature'), '+/', '-_'), '=');

        $token = $header . '.' . $payload . '.' . $signature;
        self::assertFalse(new KeycloakJwtVerificationService($http)->verifyJwt($token));
        self::assertCount(2, $http->getCalls());
    }

    public function testRejectsMalformedTokenWithoutHttp(): void
    {
        $http = new TestKeycloakHttpClient();

        self::assertFalse(new KeycloakJwtVerificationService($http)->verifyJwt('malformed.jwt.token'));
        self::assertSame([], $http->getCalls());
    }

    public function testDiscoveryFailureKeepsExistingFalseResult(): void
    {
        $http = new TestKeycloakHttpClient();
        $http->queueResult('getOpenIdConfiguration', new RuntimeException('Discovery unavailable'));

        self::assertFalse(new KeycloakJwtVerificationService($http)->verifyJwt(JwtTestFactory::buildSignedJwtToken()));
        self::assertSame(['getOpenIdConfiguration'], array_column($http->getCalls(), 'method'));
    }

    #[DataProvider('unsupportedAlgorithms')]
    public function testRejectsUnsupportedAlgorithmsBeforeHttp(string $alg): void
    {
        $http = new TestKeycloakHttpClient();

        self::assertFalse(new KeycloakJwtVerificationService($http)->verifyJwt(
            JwtTestFactory::buildSignedJwtToken(headerOverrides: ['alg' => $alg]),
        ));
        self::assertSame([], $http->getCalls());
    }

    /** @return iterable<string, array{string}> */
    public static function unsupportedAlgorithms(): iterable
    {
        yield 'none' => ['none'];
        yield 'HMAC' => ['HS256'];
        yield 'not yet supported (ADR 0008)' => ['ES256'];
    }

    public function testVerifiesWithAKeyBuiltFromModulusAndExponentWithoutCertificate(): void
    {
        $withCertificate = JwtTestFactory::signingJwk();
        $http = new TestKeycloakHttpClient();
        $http->queueResult('getOpenIdConfiguration', new OpenIdConfigurationDto(
            issuer: self::ISSUER,
            jwksUri: self::ISSUER . '/protocol/openid-connect/certs',
        ));
        $http->queueResult('findSigningKey', new JwkDto(
            kty: 'RSA',
            kid: $withCertificate->getKid(),
            use: null,
            alg: null,
            n: $withCertificate->getN(),
            e: $withCertificate->getE(),
        ));

        self::assertTrue(new KeycloakJwtVerificationService($http)->verifyJwt(JwtTestFactory::buildSignedJwtToken()));
    }

    public function testRejectsWhenTheKeyDoesNotMatchTheSignature(): void
    {
        $http = new TestKeycloakHttpClient();
        $http->queueResult('getOpenIdConfiguration', new OpenIdConfigurationDto(
            issuer: self::ISSUER,
            jwksUri: self::ISSUER . '/protocol/openid-connect/certs',
        ));
        $otherKey = openssl_pkey_new(['private_key_bits' => 2048]);
        self::assertInstanceOf(\OpenSSLAsymmetricKey::class, $otherKey);
        [$modulus, $exponent] = JwtTestFactory::rsaModulusAndExponent($otherKey);
        $http->queueResult('findSigningKey', new JwkDto(
            kty: 'RSA',
            kid: 'test-key',
            use: 'sig',
            alg: 'RS256',
            n: rtrim(strtr(base64_encode($modulus), '+/', '-_'), '='),
            e: rtrim(strtr(base64_encode($exponent), '+/', '-_'), '='),
        ));

        self::assertFalse(new KeycloakJwtVerificationService($http)->verifyJwt(JwtTestFactory::buildSignedJwtToken()));
    }

    /**
     * @return iterable<string, array{array<string, int>, bool}>
     */
    public static function temporalBoundaries(): iterable
    {
        $now = new MutableClock()->now()->getTimestamp();

        yield 'expires now' => [['exp' => $now, 'iat' => $now - 60], false];
        yield 'expires in one second' => [['exp' => $now + 1, 'iat' => $now - 60], true];
        yield 'issued 300 s ahead (allowed skew)' => [['exp' => $now + 3600, 'iat' => $now + 300], true];
        yield 'issued 301 s ahead' => [['exp' => $now + 3600, 'iat' => $now + 301], false];
    }

    /**
     * @param array<string, int> $claims
     */
    #[DataProvider('temporalBoundaries')]
    public function testAppliesTheTemporalBoundariesExactly(array $claims, bool $accepted): void
    {
        $verifier = new KeycloakJwtVerificationService($this->configuredHttpClient(), clock: new MutableClock());

        $token = JwtTestFactory::buildSignedJwtToken(payloadOverrides: $claims);

        self::assertSame($accepted, $verifier->verifyJwt($token));
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function algorithmsAndKeySizes(): iterable
    {
        // Key sizes whose base64url modulus needs 0, 1 and 2 padding characters.
        yield 'RS256, 3072 bits' => ['RS256', 3072];
        yield 'RS384, 2048 bits' => ['RS384', 2048];
        yield 'RS512, 1024 bits' => ['RS512', 1024];
    }

    #[DataProvider('algorithmsAndKeySizes')]
    public function testVerifiesEverySupportedAlgorithmWithAModulusOnlyKey(string $algorithm, int $bits): void
    {
        $key = openssl_pkey_new(['private_key_bits' => $bits, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertInstanceOf(OpenSSLAsymmetricKey::class, $key);
        $http = new TestKeycloakHttpClient();
        $http->queueResult('getOpenIdConfiguration', new OpenIdConfigurationDto(
            issuer: self::ISSUER,
            jwksUri: self::ISSUER . '/protocol/openid-connect/certs',
        ));
        $http->queueResult('findSigningKey', JwtTestFactory::jwkFor($key));

        self::assertTrue(new KeycloakJwtVerificationService($http)->verifyJwt(
            JwtTestFactory::buildTokenSignedWith($key, $algorithm),
        ));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function issuersWithoutRealm(): iterable
    {
        yield 'no path' => ['http://localhost:8080'];
        yield 'root path' => ['http://localhost:8080/'];
        yield 'no realm after /realms/' => ['http://localhost:8080/realms/'];
        yield 'no realms segment' => ['http://localhost:8080/auth/master'];
        yield 'empty realm' => ['http://localhost:8080/realms//master'];
    }

    #[DataProvider('issuersWithoutRealm')]
    public function testRejectsAnIssuerWithoutARealmBeforeHttp(string $issuer): void
    {
        $http = new TestKeycloakHttpClient();

        self::assertFalse(new KeycloakJwtVerificationService($http)->verifyJwt(
            JwtTestFactory::buildSignedJwtToken(payloadOverrides: ['iss' => $issuer]),
        ));
        self::assertSame([], $http->getCalls());
    }

    public function testFindsTheRealmBehindAContextPath(): void
    {
        $issuer = 'http://localhost:8080/auth/realms/master';
        $http = new TestKeycloakHttpClient();
        $http->queueResult('getOpenIdConfiguration', new OpenIdConfigurationDto(
            issuer: $issuer,
            jwksUri: $issuer . '/protocol/openid-connect/certs',
        ));
        $http->queueResult('findSigningKey', JwtTestFactory::signingJwk());

        self::assertTrue(new KeycloakJwtVerificationService($http)->verifyJwt(
            JwtTestFactory::buildSignedJwtToken(payloadOverrides: ['iss' => $issuer]),
        ));
        self::assertSame('master', $http->getCalls()[0]['args'][0] ?? null);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function unusableModulusOrExponent(): iterable
    {
        $valid = JwtTestFactory::signingJwk();

        yield 'modulus is not base64url' => ['not base64!', $valid->getE()];
        yield 'exponent is not base64url' => [$valid->getN(), 'not base64!'];
        yield 'modulus of zero bytes' => ['AAAA', $valid->getE()];
    }

    #[DataProvider('unusableModulusOrExponent')]
    public function testRejectsAKeyWithAnUnusableModulusOrExponent(string $modulus, string $exponent): void
    {
        $http = new TestKeycloakHttpClient();
        $http->queueResult('getOpenIdConfiguration', new OpenIdConfigurationDto(
            issuer: self::ISSUER,
            jwksUri: self::ISSUER . '/protocol/openid-connect/certs',
        ));
        $http->queueResult('findSigningKey', new JwkDto(
            kty: 'RSA',
            kid: 'test-key',
            use: 'sig',
            alg: 'RS256',
            n: $modulus,
            e: $exponent,
        ));

        self::assertFalse(new KeycloakJwtVerificationService($http)->verifyJwt(JwtTestFactory::buildSignedJwtToken()));
    }

    /**
     * Operators diagnose rejected tokens from these debug records; the token itself is never logged, only its
     * fingerprint.
     */
    public function testLogsEachOutcomeWithTheTokenFingerprintAndItsDetails(): void
    {
        $cases = [
            ['malformed.jwt.token', new TestKeycloakHttpClient(), 'unable to parse token', ['exception_message']],
            [
                JwtTestFactory::buildSignedJwtToken(payloadOverrides: ['exp' => time() - 10]),
                new TestKeycloakHttpClient(),
                'temporal claims check failed',
                ['reason', 'exp', 'iat'],
            ],
            [
                JwtTestFactory::buildSignedJwtToken(headerOverrides: ['alg' => 'HS256']),
                new TestKeycloakHttpClient(),
                'unsupported signing algorithm',
                ['alg'],
            ],
            [
                JwtTestFactory::buildSignedJwtToken(payloadOverrides: ['iss' => 'http://localhost:8080/']),
                new TestKeycloakHttpClient(),
                'realm cannot be extracted',
                ['issuer'],
            ],
            [
                JwtTestFactory::buildSignedJwtToken(),
                $this->httpClientFailingDiscovery(),
                'unable to obtain OpenID configuration',
                ['realm', 'kid', 'exception_message'],
            ],
            [
                JwtTestFactory::buildSignedJwtToken(),
                $this->httpClientWithForeignIssuer(),
                'discovery issuer does not match',
                ['reason'],
            ],
            [
                $this->tamperedToken(),
                $this->configuredHttpClient(),
                'signature verification returned false',
                ['realm', 'kid', 'alg'],
            ],
            [
                JwtTestFactory::buildSignedJwtToken(),
                $this->configuredHttpClient(),
                'JWT verification succeeded',
                ['realm', 'kid'],
            ],
        ];

        foreach ($cases as [$token, $http, $message, $keys]) {
            $logger = new CollectingLogger();
            new KeycloakJwtVerificationService($http, $logger)->verifyJwt($token);

            $records = $logger->recordsAt('debug');
            self::assertCount(1, $records, $message);
            self::assertStringContainsString($message, $records[0]['message']);
            self::assertSame(sha1($token), $records[0]['context']['jwt_fingerprint'] ?? null, $message);
            foreach ($keys as $key) {
                self::assertArrayHasKey($key, $records[0]['context'], $message);
            }
            self::assertStringNotContainsString($token, json_encode($records, JSON_THROW_ON_ERROR), $message);
        }
    }

    private function tamperedToken(): string
    {
        [$header, $payload] = explode('.', JwtTestFactory::buildSignedJwtToken());

        return $header . '.' . $payload . '.' . rtrim(strtr(base64_encode('invalid-signature'), '+/', '-_'), '=');
    }

    private function httpClientFailingDiscovery(): TestKeycloakHttpClient
    {
        $http = new TestKeycloakHttpClient();
        $http->queueResult('getOpenIdConfiguration', new RuntimeException('Discovery unavailable'));

        return $http;
    }

    private function httpClientWithForeignIssuer(): TestKeycloakHttpClient
    {
        $http = new TestKeycloakHttpClient();
        $http->queueResult('getOpenIdConfiguration', new OpenIdConfigurationDto(
            issuer: 'https://another.example.test/realms/master',
            jwksUri: self::ISSUER . '/protocol/openid-connect/certs',
        ));

        return $http;
    }

    private function configuredHttpClient(): TestKeycloakHttpClient
    {
        $http = new TestKeycloakHttpClient();
        $http->queueResult('getOpenIdConfiguration', new OpenIdConfigurationDto(
            issuer: self::ISSUER,
            jwksUri: self::ISSUER . '/protocol/openid-connect/certs',
        ));
        $http->queueResult('findSigningKey', JwtTestFactory::signingJwk());

        return $http;
    }
}
