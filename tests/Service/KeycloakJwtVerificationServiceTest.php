<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Tests\Service;

use Apacheborys\KeycloakPhpClient\DTO\Response\Oidc\JwkDto;
use Apacheborys\KeycloakPhpClient\DTO\Response\Oidc\OpenIdConfigurationDto;
use Apacheborys\KeycloakPhpClient\Http\Test\TestKeycloakHttpClient;
use Apacheborys\KeycloakPhpClient\Service\KeycloakJwtAcceptanceServiceInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakJwtVerificationService;
use Apacheborys\KeycloakPhpClient\Service\KeycloakJwtVerificationServiceInterface;
use Apacheborys\KeycloakPhpClient\Tests\Support\JwtTestFactory;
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

        self::assertInstanceOf(KeycloakJwtVerificationServiceInterface::class, $verifier);
        self::assertNotInstanceOf(KeycloakJwtAcceptanceServiceInterface::class, $verifier);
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

    #[DataProvider('invalidTemporalClaims')]
    public function testRejectsExpiredOrFutureIssuedTokensBeforeHttp(array $claims): void
    {
        $http = new TestKeycloakHttpClient();

        self::assertFalse(new KeycloakJwtVerificationService($http)->verifyJwt(
            JwtTestFactory::buildSignedJwtToken(payloadOverrides: $claims),
        ));
        self::assertSame([], $http->getCalls());
    }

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
        $details = openssl_pkey_get_details(openssl_pkey_new(['private_key_bits' => 2048]));
        self::assertIsArray($details);
        $http->queueResult('findSigningKey', new JwkDto(
            kty: 'RSA',
            kid: 'test-key',
            use: 'sig',
            alg: 'RS256',
            n: rtrim(strtr(base64_encode($details['rsa']['n']), '+/', '-_'), '='),
            e: rtrim(strtr(base64_encode($details['rsa']['e']), '+/', '-_'), '='),
        ));

        self::assertFalse(new KeycloakJwtVerificationService($http)->verifyJwt(JwtTestFactory::buildSignedJwtToken()));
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
