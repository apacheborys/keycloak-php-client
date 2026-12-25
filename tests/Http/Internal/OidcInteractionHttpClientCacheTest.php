<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Tests\Http\Internal;

use Apacheborys\KeycloakPhpClient\Cache\InMemoryCachePool;
use Apacheborys\KeycloakPhpClient\Http\ClientScopeManagementHttpClientInterface;
use Apacheborys\KeycloakPhpClient\Http\Internal\KeycloakHttpCore;
use Apacheborys\KeycloakPhpClient\Http\Internal\OidcInteractionHttpClient;
use Apacheborys\KeycloakPhpClient\Http\KeycloakHttpClient;
use Apacheborys\KeycloakPhpClient\Http\RoleManagementHttpClientInterface;
use Apacheborys\KeycloakPhpClient\Http\UserManagementHttpClientInterface;
use Apacheborys\KeycloakPhpClient\Http\UserProfileManagementHttpClientInterface;
use Apacheborys\KeycloakPhpClient\Tests\Support\Http\NativePsr18Client;
use Apacheborys\KeycloakPhpClient\Tests\Support\Http\SimpleRequestFactory;
use Apacheborys\KeycloakPhpClient\Tests\Support\Http\SimpleStreamFactory;
use Apacheborys\KeycloakPhpClient\Tests\Support\JwtTestFactory;
use Apacheborys\KeycloakPhpClient\Tests\Support\MockServer\PhpMockServer;
use Apacheborys\KeycloakPhpClient\Token\ClientCredentialsTokenProvider;
use Apacheborys\KeycloakPhpClient\ValueObject\KeycloakClientConfig;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class OidcInteractionHttpClientCacheTest extends TestCase
{
    private ?PhpMockServer $server = null;

    private function server(): PhpMockServer
    {
        self::assertNotNull($this->server, 'setUp() starts the mock server.');

        return $this->server;
    }
    private KeycloakHttpClient $client;
    private InMemoryCachePool $cache;

    protected function setUp(): void
    {
        try {
            $this->server = new PhpMockServer();
        } catch (RuntimeException $exception) {
            self::markTestSkipped(
                'Local HTTP server is not available in this environment: ' . $exception->getMessage(),
            );
        }

        $cache = new InMemoryCachePool();
        $this->cache = $cache;
        $core = new KeycloakHttpCore(
            baseUrl: $this->server()->getBaseUrl(),
            httpClient: new NativePsr18Client(),
            requestFactory: new SimpleRequestFactory(),
            streamFactory: new SimpleStreamFactory(),
        );
        $accessTokenProvider = new ClientCredentialsTokenProvider(
            oidcInteractionHttpClient: new OidcInteractionHttpClient(
                httpCore: $core,
            ),
            config: new KeycloakClientConfig(
                baseUrl: $this->server()->getBaseUrl(),
                clientRealm: 'master',
                clientId: 'backend',
                clientSecret: 'secret',
            ),
            cache: $cache,
        );

        $oidcInteraction = new OidcInteractionHttpClient(
            httpCore: $core,
            accessTokenProvider: $accessTokenProvider,
        );

        $this->client = new KeycloakHttpClient(
            userManagement: self::createStub(UserManagementHttpClientInterface::class),
            roleManagement: self::createStub(RoleManagementHttpClientInterface::class),
            clientScopeManagement: self::createStub(ClientScopeManagementHttpClientInterface::class),
            userProfileManagement: self::createStub(UserProfileManagementHttpClientInterface::class),
            oidcInteraction: $oidcInteraction,
            baseUrl: $this->server()->getBaseUrl(),
            clientId: 'backend',
            cache: $cache,
        );
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
    }

    public function testOpenIdConfigurationCacheHitAfterMiss(): void
    {
        $this->server()->setScenario(
            [
                'GET /realms/master/.well-known/openid-configuration' => [
                    [
                        'status' => 200,
                        'headers' => ['Content-Type' => 'application/json'],
                        'body' => json_encode(
                            [
                                'issuer' => 'http://issuer.example/realms/master',
                                'jwks_uri' => 'http://issuer.example/realms/master/certs-v1',
                            ],
                            JSON_THROW_ON_ERROR,
                        ),
                    ],
                ],
            ],
        );

        $first = $this->client->getOpenIdConfiguration('master', true);
        $second = $this->client->getOpenIdConfiguration('master', true);

        self::assertSame('http://issuer.example/realms/master/certs-v1', $first->getJwksUri());
        self::assertSame($first->getJwksUri(), $second->getJwksUri());
        self::assertCount(1, $this->server()->getRequests());
    }

    public function testOpenIdConfigurationRefreshBypassesCache(): void
    {
        $this->server()->setScenario(
            [
                'GET /realms/master/.well-known/openid-configuration' => [
                    [
                        'status' => 200,
                        'headers' => ['Content-Type' => 'application/json'],
                        'body' => json_encode(
                            [
                                'issuer' => 'http://issuer.example/realms/master',
                                'jwks_uri' => 'http://issuer.example/realms/master/certs-v1',
                            ],
                            JSON_THROW_ON_ERROR,
                        ),
                    ],
                    [
                        'status' => 200,
                        'headers' => ['Content-Type' => 'application/json'],
                        'body' => json_encode(
                            [
                                'issuer' => 'http://issuer.example/realms/master',
                                'jwks_uri' => 'http://issuer.example/realms/master/certs-v2',
                            ],
                            JSON_THROW_ON_ERROR,
                        ),
                    ],
                ],
            ],
        );

        $cached = $this->client->getOpenIdConfiguration('master', true);
        $refreshed = $this->client->getOpenIdConfiguration('master', false);

        self::assertSame('http://issuer.example/realms/master/certs-v1', $cached->getJwksUri());
        self::assertSame('http://issuer.example/realms/master/certs-v2', $refreshed->getJwksUri());
        self::assertCount(2, $this->server()->getRequests());
    }

    public function testSigningKeyIsFetchedOnceOverHttpAndServedFromThePool(): void
    {
        $certsUri = $this->server()->getBaseUrl() . '/realms/master/protocol/openid-connect/certs';
        $this->server()->setScenario(
            [
                'GET /realms/master/.well-known/openid-configuration' => [
                    [
                        'status' => 200,
                        'headers' => ['Content-Type' => 'application/json'],
                        'body' => json_encode(
                            ['issuer' => 'http://issuer.example/realms/master', 'jwks_uri' => $certsUri],
                            JSON_THROW_ON_ERROR,
                        ),
                    ],
                ],
                'GET /realms/master/protocol/openid-connect/certs' => [
                    [
                        'status' => 200,
                        'headers' => ['Content-Type' => 'application/json', 'Cache-Control' => 'no-cache'],
                        'body' => json_encode(
                            [
                                'keys' => [
                                    ['kid' => 'sig-1', 'kty' => 'RSA', 'use' => 'sig', 'alg' => 'RS256',
                                        'n' => 'signing-modulus', 'e' => 'AQAB'],
                                    ['kid' => 'enc-1', 'kty' => 'RSA', 'use' => 'enc', 'alg' => 'RSA-OAEP',
                                        'n' => 'encryption-modulus', 'e' => 'AQAB'],
                                    ['kid' => 'ec-1', 'kty' => 'EC', 'use' => 'sig', 'alg' => 'ES256',
                                        'crv' => 'P-256', 'x' => 'x', 'y' => 'y'],
                                ],
                            ],
                            JSON_THROW_ON_ERROR,
                        ),
                    ],
                ],
            ],
        );

        $fromMiss = $this->client->findSigningKey('master', 'sig-1', 'RS256');
        self::assertNotNull($fromMiss);
        self::assertSame('signing-modulus', $fromMiss->getN());
        self::assertCount(2, $this->server()->getRequests(), 'discovery + certs');

        self::assertSame('signing-modulus', $this->client->findSigningKey('master', 'sig-1', 'RS256')?->getN());
        self::assertNull($this->client->findSigningKey('master', 'enc-1', 'RS256'), 'encryption key never used');
        self::assertNull($this->client->findSigningKey('master', 'sig-1', 'RS512'), 'alg must match');
        self::assertCount(2, $this->server()->getRequests(), 'served from the pool; Cache-Control ignored');
        self::assertCount(2, $this->client->getJwks('master')->getKeys(), 'EC key skipped, set still usable');
    }

    public function testAvailableRealmsCacheHitAfterMiss(): void
    {
        $this->seedAccessToken();
        $this->server()->setScenario(
            [
                'GET /admin/realms?briefRepresentation=true' => [
                    [
                        'status' => 200,
                        'headers' => ['Content-Type' => 'application/json'],
                        'body' => json_encode(
                            [
                                ['realm' => 'master'],
                            ],
                            JSON_THROW_ON_ERROR,
                        ),
                    ],
                ],
            ],
        );

        $first = $this->client->getAvailableRealms();
        $second = $this->client->getAvailableRealms();

        self::assertCount(1, $first);
        self::assertSame('master', $first[0]->jsonSerialize()['realm']);
        self::assertCount(1, $second);
        self::assertCount(1, $this->server()->getRequests());
    }

    private function seedAccessToken(): void
    {
        $cacheKey = 'keycloak.access_token.' . sha1($this->server()->getBaseUrl() . '|master|backend');
        $cacheItem = $this->cache->getItem($cacheKey);
        $cacheItem->set(JwtTestFactory::buildJwtToken());
        $cacheItem->expiresAfter(3600);
        $this->cache->save($cacheItem);
    }
}
