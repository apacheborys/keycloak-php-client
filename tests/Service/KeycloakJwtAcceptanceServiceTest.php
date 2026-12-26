<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Tests\Service;

use Apacheborys\KeycloakPhpClient\DTO\Response\Oidc\OpenIdConfigurationDto;
use Apacheborys\KeycloakPhpClient\Http\Test\TestKeycloakHttpClient;
use Apacheborys\KeycloakPhpClient\Service\KeycloakJwtAcceptanceServiceInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakServiceFactory;
use Apacheborys\KeycloakPhpClient\Tests\Support\JwtTestFactory;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class KeycloakJwtAcceptanceServiceTest extends TestCase
{
    private const string ISSUER = 'https://identity.example.test/realms/demo';
    private const string JWKS_URI = self::ISSUER . '/protocol/openid-connect/certs';

    /**
     * @param array<string, mixed> $overrides
     * @param list<string> $audiences
     */
    #[DataProvider('acceptedClaims')]
    public function testAcceptsMatchingIssuerAndAudience(array $overrides, array $audiences): void
    {
        $http = $this->configuredHttpClient();
        $service = $this->createService($http);

        self::assertTrue($service->verifyJwt(
            $this->signedToken($overrides),
            ['https://identity.example.test/realms/other', self::ISSUER],
            $audiences,
        ));
        self::assertSame(['getOpenIdConfiguration', 'findSigningKey'], array_column($http->getCalls(), 'method'));
    }

    /** @return iterable<string, array{array<string, mixed>, list<string>}> */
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

    /**
     * @param array<string, mixed> $overrides
     * @param list<string> $remove
     */
    #[DataProvider('rejectedClaims')]
    public function testRejectsUnacceptableClaimsBeforeAnyHttpCall(array $overrides, array $remove = []): void
    {
        $http = new TestKeycloakHttpClient();
        $service = $this->createService($http);

        self::assertFalse($service->verifyJwt($this->signedToken($overrides, $remove), [self::ISSUER], ['orders-api']));
        self::assertSame([], $http->getCalls());
    }

    /** @return iterable<string, array{0: array<string, mixed>, 1?: list<string>}> */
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
        $service = $this->createService($http);
        [$header, $payload] = explode('.', $this->signedToken());
        $token = $header . '.' . $payload . '.' . self::encode('invalid-signature');

        self::assertFalse($service->verifyJwt($token, [self::ISSUER], ['orders-api']));
        self::assertCount(2, $http->getCalls());
    }

    public function testRejectsMalformedJwt(): void
    {
        $http = new TestKeycloakHttpClient();

        self::assertFalse($this->createService($http)->verifyJwt(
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

        self::assertFalse($this->createService($http)->verifyJwt(
            $this->signedToken(),
            [self::ISSUER],
            ['orders-api'],
        ));
        self::assertSame(['getOpenIdConfiguration'], array_column($http->getCalls(), 'method'));
    }

    /**
     * @param array<mixed> $issuers
     * @param array<mixed> $audiences
     */
    #[DataProvider('invalidAllowlists')]
    public function testRejectsInvalidSettingsBeforeParsingToken(
        array $issuers,
        array $audiences,
        string $parameter,
    ): void {
        $http = new TestKeycloakHttpClient();
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs($parameter . ' must be a non-empty list of non-empty strings.');

        try {
            // @phpstan-ignore argument.type, argument.type (an untyped caller passes invalid allowlists)
            $this->createService($http)->verifyJwt('malformed.jwt.token', $issuers, $audiences);
        } finally {
            self::assertSame([], $http->getCalls());
        }
    }

    /** @return iterable<string, array{array<mixed>, array<mixed>, string}> */
    public static function invalidAllowlists(): iterable
    {
        yield 'empty issuers' => [[], ['orders-api'], 'allowedIssuers'];
        yield 'empty audiences' => [[self::ISSUER], [], 'allowedAudiences'];
        yield 'blank issuer' => [['   '], ['orders-api'], 'allowedIssuers'];
        yield 'blank audience' => [[self::ISSUER], ['   '], 'allowedAudiences'];
        yield 'empty issuer string' => [[''], ['orders-api'], 'allowedIssuers'];
        yield 'empty audience string' => [[self::ISSUER], [''], 'allowedAudiences'];
        yield 'non-string issuer' => [[42], ['orders-api'], 'allowedIssuers'];
        yield 'non-string audience' => [[self::ISSUER], [42], 'allowedAudiences'];
        yield 'null issuer element' => [[null], ['orders-api'], 'allowedIssuers'];
        yield 'null audience element' => [[self::ISSUER], [null], 'allowedAudiences'];
        yield 'mixed issuer list' => [[self::ISSUER, false], ['orders-api'], 'allowedIssuers'];
        yield 'mixed audience list' => [[self::ISSUER], ['orders-api', false], 'allowedAudiences'];
        yield 'associative issuer list' => [['issuer' => self::ISSUER], ['orders-api'], 'allowedIssuers'];
        yield 'associative audience list' => [[self::ISSUER], ['audience' => 'orders-api'], 'allowedAudiences'];
    }

    /** @param array<string, mixed> $overrides */
    #[DataProvider('loggedRejections')]
    public function testLogsRejectionReasonWithoutTokenOrClaims(
        array $overrides,
        ?string $rawToken,
        string $reason,
    ): void {
        $http = new TestKeycloakHttpClient();
        $jwt = $rawToken ?? $this->signedToken(array_replace(['name' => 'sensitive-user-data'], $overrides));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('debug')->with(
            self::stringStartsWith('JWT acceptance failed:'),
            ['jwt_fingerprint' => sha1($jwt), 'reason' => $reason],
        );
        $service = new KeycloakServiceFactory()->create(httpClient: $http, mappers: [], logger: $logger);

        self::assertFalse($service->verifyJwt($jwt, [self::ISSUER], ['orders-api']));
        self::assertSame([], $http->getCalls());
    }

    /** @return iterable<string, array{array<string, mixed>, ?string, string}> */
    public static function loggedRejections(): iterable
    {
        yield 'malformed token' => [[], 'malformed.jwt.token', 'token_parse_failed'];
        yield 'issuer mismatch' => [['iss' => 'https://another.example.test/realms/demo'], null, 'issuer_not_allowed'];
        yield 'audience mismatch' => [['aud' => 'account', 'azp' => 'orders-api'], null, 'audience_not_allowed'];
        // An ID token: same key and issuer, audience = the client. Rejected even with every other claim present.
        yield 'ID token' => [['typ' => 'ID'], null, 'token_type_not_allowed'];
        yield 'refresh token type' => [['typ' => 'Refresh'], null, 'token_type_not_allowed'];
        yield 'type in another case' => [['typ' => 'bearer'], null, 'token_type_not_allowed'];
    }

    private function configuredHttpClient(): TestKeycloakHttpClient
    {
        $http = new TestKeycloakHttpClient();
        $http->queueResult('getOpenIdConfiguration', new OpenIdConfigurationDto(
            issuer: self::ISSUER,
            jwksUri: self::JWKS_URI,
        ));
        $http->queueResult('findSigningKey', JwtTestFactory::signingJwk());

        return $http;
    }

    /**
     * @param array<string, mixed> $overrides
     * @param list<string> $remove
     */
    private function signedToken(array $overrides = [], array $remove = []): string
    {
        return JwtTestFactory::buildSignedJwtToken(
            payloadOverrides: array_replace(['iss' => self::ISSUER, 'aud' => 'orders-api'], $overrides),
            removedClaims: $remove,
        );
    }

    private function createService(TestKeycloakHttpClient $http): KeycloakJwtAcceptanceServiceInterface
    {
        return new KeycloakServiceFactory()->create(httpClient: $http, mappers: []);
    }

    private static function encode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
