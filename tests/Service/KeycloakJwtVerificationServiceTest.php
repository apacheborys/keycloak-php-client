<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Tests\Service;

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
        self::assertSame(['getOpenIdConfiguration', 'getJwk'], array_column($http->getCalls(), 'method'));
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

        self::assertFalse(new KeycloakJwtVerificationService($http)->verifyJwt($header . '.' . $payload . '.' . $signature));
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

    private function configuredHttpClient(): TestKeycloakHttpClient
    {
        $http = new TestKeycloakHttpClient();
        $http->queueResult('getOpenIdConfiguration', new OpenIdConfigurationDto(
            issuer: self::ISSUER,
            jwksUri: self::ISSUER . '/protocol/openid-connect/certs',
        ));
        $http->queueResult('getJwk', JwtTestFactory::signingJwk());

        return $http;
    }
}
