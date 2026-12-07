<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Tests\Service;

use Apacheborys\KeycloakPhpClient\DTO\Response\Oidc\JwkDto;
use Apacheborys\KeycloakPhpClient\DTO\Response\Oidc\OpenIdConfigurationDto;
use Apacheborys\KeycloakPhpClient\Http\Test\TestKeycloakHttpClient;
use Apacheborys\KeycloakPhpClient\Service\KeycloakJwtVerificationService;
use Apacheborys\KeycloakPhpClient\Tests\Support\JwtTestFactory;
use InvalidArgumentException;
use OpenSSLAsymmetricKey;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class KeycloakJwtVerificationServiceTest extends TestCase
{
    private const string ISSUER = 'https://identity.example.test/realms/demo';
    private const string JWKS_URI = self::ISSUER . '/protocol/openid-connect/certs';
    private static OpenSSLAsymmetricKey $privateKey;
    private static JwkDto $jwk;

    public static function setUpBeforeClass(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertInstanceOf(OpenSSLAsymmetricKey::class, $key);
        self::$privateKey = $key;
        $csr = openssl_csr_new(['commonName' => 'identity.example.test'], $key, ['digest_alg' => 'sha256']);
        self::assertNotFalse($csr);
        $certificate = openssl_csr_sign($csr, null, $key, 1, ['digest_alg' => 'sha256']);
        self::assertNotFalse($certificate);
        self::assertTrue(openssl_x509_export($certificate, $pem));
        $details = openssl_pkey_get_details($key);
        self::assertIsArray($details);
        self::$jwk = new JwkDto(
            kty: 'RSA',
            kid: 'test-key',
            use: 'sig',
            alg: 'RS256',
            n: self::encode($details['rsa']['n']),
            e: self::encode($details['rsa']['e']),
            x5c: [preg_replace('/-----BEGIN CERTIFICATE-----|-----END CERTIFICATE-----|\s+/', '', $pem)],
        );
    }

    #[DataProvider('acceptedClaims')]
    public function testAcceptsMatchingIssuerAndAudience(array $overrides, array $audiences): void
    {
        $http = $this->configuredHttpClient();
        $service = new KeycloakJwtVerificationService($http);

        self::assertTrue($service->verifyJwt(
            $this->signedToken($overrides),
            ['https://identity.example.test/realms/other', self::ISSUER],
            $audiences,
        ));
        self::assertSame(['getOpenIdConfiguration', 'getJwk'], array_column($http->getCalls(), 'method'));
    }

    public static function acceptedClaims(): iterable
    {
        yield 'string audience' => [['aud' => 'orders-api'], ['orders-api']];
        yield 'single-element array' => [['aud' => ['orders-api']], ['orders-api']];
        yield 'multiple token audiences' => [['aud' => ['account', 'orders-api']], ['orders-api']];
        yield 'one of multiple accepted audiences' => [['aud' => 'orders-v2-api'], ['orders-api', 'orders-v2-api']];
        yield 'requesting client differs from resource' => [['azp' => 'frontend-client'], ['orders-api']];
        yield 'requesting client equals resource' => [['azp' => 'orders-api'], ['orders-api']];
        yield 'issued within existing future clock skew' => [['iat' => time() + 120], ['orders-api']];
    }

    #[DataProvider('rejectedClaims')]
    public function testRejectsUnacceptableClaimsBeforeAnyHttpCall(array $overrides, array $remove = []): void
    {
        $http = new TestKeycloakHttpClient();
        $service = new KeycloakJwtVerificationService($http);

        self::assertFalse($service->verifyJwt($this->signedToken($overrides, $remove), [self::ISSUER], ['orders-api']));
        self::assertSame([], $http->getCalls());
    }

    public static function rejectedClaims(): iterable
    {
        yield 'different issuer host, same realm' => [['iss' => 'https://another.example.test/realms/demo']];
        yield 'different issuer scheme' => [['iss' => 'http://identity.example.test/realms/demo']];
        yield 'different issuer port' => [['iss' => 'https://identity.example.test:8443/realms/demo']];
        yield 'explicit default port is not normalized' => [['iss' => 'https://identity.example.test:443/realms/demo']];
        yield 'different issuer realm' => [['iss' => 'https://identity.example.test/realms/other']];
        yield 'issuer differs only in case' => [['iss' => 'https://IDENTITY.example.test/realms/demo']];
        yield 'issuer has trailing slash' => [['iss' => self::ISSUER . '/']];
        yield 'issuer has extra path' => [['iss' => self::ISSUER . '/extra']];
        yield 'issuer has query' => [['iss' => self::ISSUER . '?other=issuer']];
        yield 'issuer has fragment' => [['iss' => self::ISSUER . '#other']];
        yield 'malformed issuer' => [['iss' => 'not-a-url']];
        yield 'null issuer' => [['iss' => null]];
        yield 'missing issuer' => [[], ['iss']];
        yield 'different audience string' => [['aud' => 'another-api']];
        yield 'different audience array' => [['aud' => ['account', 'another-api']]];
        yield 'audience differs only in case' => [['aud' => 'Orders-API']];
        yield 'missing audience' => [[], ['aud']];
        yield 'empty audience string' => [['aud' => '']];
        yield 'empty audience array' => [['aud' => []]];
        yield 'null audience' => [['aud' => null]];
        yield 'numeric audience' => [['aud' => 42]];
        yield 'boolean audience' => [['aud' => true]];
        yield 'object audience' => [['aud' => (object) ['api' => 'orders-api']]];
        yield 'object audience with numeric keys' => [['aud' => (object) ['0' => 'orders-api']]];
        yield 'mixed audience array' => [['aud' => ['orders-api', 42]]];
        yield 'nested audience array' => [['aud' => [['orders-api']]]];
        yield 'empty audience element' => [['aud' => ['orders-api', '']]];
        yield 'matching azp cannot replace wrong audience' => [['aud' => 'account', 'azp' => 'orders-api']];
        yield 'matching azp cannot replace missing audience' => [['azp' => 'orders-api'], ['aud']];
        yield 'expired token' => [['exp' => time() - 3600]];
        yield 'issued outside future clock skew' => [['iat' => time() + 3600]];
    }

    public function testRejectsInvalidSignatureEvenWhenClaimsMatch(): void
    {
        $http = $this->configuredHttpClient();
        $service = new KeycloakJwtVerificationService($http);
        [$header, $payload] = explode('.', $this->signedToken());
        $token = $header . '.' . $payload . '.' . self::encode('invalid-signature');

        self::assertFalse($service->verifyJwt($token, [self::ISSUER], ['orders-api']));
        self::assertCount(2, $http->getCalls());
    }

    public function testRejectsMalformedJwt(): void
    {
        $http = new TestKeycloakHttpClient();

        self::assertFalse(new KeycloakJwtVerificationService($http)->verifyJwt(
            'malformed.jwt.token',
            [self::ISSUER],
            ['orders-api'],
        ));
        self::assertSame([], $http->getCalls());
    }

    public function testRejectsDiscoveryFromAnotherIssuerWithoutFetchingItsKey(): void
    {
        $http = new TestKeycloakHttpClient();
        $http->queueResult('getOpenIdConfiguration', new OpenIdConfigurationDto(
            issuer: 'https://another.example.test/realms/demo',
            jwksUri: self::JWKS_URI,
        ));

        self::assertFalse(new KeycloakJwtVerificationService($http)->verifyJwt(
            $this->signedToken(),
            [self::ISSUER],
            ['orders-api'],
        ));
        self::assertSame(['getOpenIdConfiguration'], array_column($http->getCalls(), 'method'));
    }

    #[DataProvider('invalidAllowlists')]
    public function testRejectsInvalidSettingsBeforeParsingToken(array $issuers, array $audiences): void
    {
        $http = new TestKeycloakHttpClient();
        $this->expectException(InvalidArgumentException::class);

        try {
            new KeycloakJwtVerificationService($http)->verifyJwt('malformed.jwt.token', $issuers, $audiences);
        } finally {
            self::assertSame([], $http->getCalls());
        }
    }

    public static function invalidAllowlists(): iterable
    {
        yield 'empty issuers' => [[], ['orders-api']];
        yield 'empty audiences' => [[self::ISSUER], []];
        yield 'blank issuer' => [['   '], ['orders-api']];
        yield 'blank audience' => [[self::ISSUER], ['   ']];
        yield 'empty issuer string' => [[''], ['orders-api']];
        yield 'empty audience string' => [[self::ISSUER], ['']];
        yield 'non-string issuer' => [[42], ['orders-api']];
        yield 'non-string audience' => [[self::ISSUER], [42]];
        yield 'null issuer element' => [[null], ['orders-api']];
        yield 'null audience element' => [[self::ISSUER], [null]];
        yield 'mixed issuer list' => [[self::ISSUER, false], ['orders-api']];
        yield 'mixed audience list' => [[self::ISSUER], ['orders-api', false]];
        yield 'associative issuer list' => [['issuer' => self::ISSUER], ['orders-api']];
        yield 'associative audience list' => [[self::ISSUER], ['audience' => 'orders-api']];
    }

    private function configuredHttpClient(): TestKeycloakHttpClient
    {
        $http = new TestKeycloakHttpClient();
        $http->queueResult('getOpenIdConfiguration', new OpenIdConfigurationDto(
            issuer: self::ISSUER,
            jwksUri: self::JWKS_URI,
        ));
        $http->queueResult('getJwk', self::$jwk);

        return $http;
    }

    private function signedToken(array $overrides = [], array $remove = []): string
    {
        [$header, $encodedPayload] = explode('.', JwtTestFactory::buildJwtToken(
            payloadOverrides: array_replace(['iss' => self::ISSUER, 'aud' => 'orders-api'], $overrides),
            headerOverrides: ['kid' => 'test-key'],
        ));
        $payload = json_decode(base64_decode(strtr($encodedPayload, '-_', '+/')), flags: JSON_THROW_ON_ERROR);
        self::assertInstanceOf(\stdClass::class, $payload);
        foreach ($remove as $claim) {
            unset($payload->{$claim});
        }
        $input = $header . '.' . self::encode(json_encode($payload, JSON_THROW_ON_ERROR));
        self::assertTrue(openssl_sign($input, $signature, self::$privateKey, OPENSSL_ALGO_SHA256));

        return $input . '.' . self::encode($signature);
    }

    private static function encode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
