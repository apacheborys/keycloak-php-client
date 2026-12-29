<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Http;

use Apacheborys\KeycloakPhpClient\Cache\SimpleCachePool;
use Apacheborys\KeycloakPhpClient\Http\Internal\ClientScopeManagementHttpClient;
use Apacheborys\KeycloakPhpClient\Http\Internal\EventStoreHttpClient;
use Apacheborys\KeycloakPhpClient\Http\Internal\KeycloakHttpCore;
use Apacheborys\KeycloakPhpClient\Http\Internal\OidcInteractionHttpClient;
use Apacheborys\KeycloakPhpClient\Http\Internal\RoleManagementHttpClient;
use Apacheborys\KeycloakPhpClient\Http\Internal\UserManagementHttpClient;
use Apacheborys\KeycloakPhpClient\Http\Internal\UserProfileManagementHttpClient;
use Apacheborys\KeycloakPhpClient\Http\Test\TestKeycloakHttpClient;
use Apacheborys\KeycloakPhpClient\Token\AccessTokenProviderInterface;
use Apacheborys\KeycloakPhpClient\Token\ClientCredentialsTokenProvider;
use Apacheborys\KeycloakPhpClient\ValueObject\KeycloakClientConfig;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;

final class KeycloakHttpClientFactory
{
    private const int DEFAULT_REALM_LIST_TTL = 3600;

    public function create(
        KeycloakClientConfig $config,
        ClientInterface $httpClient,
        RequestFactoryInterface $requestFactory,
        StreamFactoryInterface $streamFactory,
        CacheItemPoolInterface|CacheInterface|null $cache = null,
        ?LoggerInterface $logger = null,
        ?ClockInterface $clock = null,
    ): KeycloakHttpClientInterface {
        $cache = self::pool($cache, $logger);
        $httpCore = new KeycloakHttpCore(
            baseUrl: $config->getBaseUrl(),
            httpClient: $httpClient,
            requestFactory: $requestFactory,
            streamFactory: $streamFactory,
        );

        $accessTokenProvider = new ClientCredentialsTokenProvider(
            oidcInteractionHttpClient: new OidcInteractionHttpClient(
                httpCore: $httpCore,
            ),
            config: $config,
            cache: $cache,
        );

        $userManagement = new UserManagementHttpClient(
            httpCore: $httpCore,
            accessTokenProvider: $accessTokenProvider,
        );

        $roleManagement = new RoleManagementHttpClient(
            httpCore: $httpCore,
            accessTokenProvider: $accessTokenProvider,
        );

        $clientScopeManagement = new ClientScopeManagementHttpClient(
            httpCore: $httpCore,
            accessTokenProvider: $accessTokenProvider,
        );

        $oidcInteraction = new OidcInteractionHttpClient(
            httpCore: $httpCore,
            accessTokenProvider: $accessTokenProvider,
        );

        $userProfileManagement = new UserProfileManagementHttpClient(
            httpCore: $httpCore,
            accessTokenProvider: $accessTokenProvider,
        );

        return new KeycloakHttpClient(
            userManagement: $userManagement,
            roleManagement: $roleManagement,
            clientScopeManagement: $clientScopeManagement,
            userProfileManagement: $userProfileManagement,
            oidcInteraction: $oidcInteraction,
            baseUrl: $config->getBaseUrl(),
            clientId: $config->getClientId(),
            cache: $cache,
            realmListTtl: $config->getRealmListTtl() ?? self::DEFAULT_REALM_LIST_TTL,
            signingKeyCachePolicy: $config->getSigningKeyCachePolicy(),
            clock: $clock,
            logger: $logger,
        );
    }

    public function createClientCredentialsTokenProvider(
        KeycloakClientConfig $config,
        ClientInterface $httpClient,
        RequestFactoryInterface $requestFactory,
        StreamFactoryInterface $streamFactory,
        CacheItemPoolInterface|CacheInterface|null $cache = null,
        ?string $scope = null,
    ): AccessTokenProviderInterface {
        $httpCore = new KeycloakHttpCore(
            baseUrl: $config->getBaseUrl(),
            httpClient: $httpClient,
            requestFactory: $requestFactory,
            streamFactory: $streamFactory,
        );

        return new ClientCredentialsTokenProvider(
            oidcInteractionHttpClient: new OidcInteractionHttpClient(
                httpCore: $httpCore,
            ),
            config: $config,
            cache: self::pool($cache),
            scope: $scope,
        );
    }

    /**
     * Keycloak's stored events, for KeycloakEventFeed. The config's client needs the realm-management role
     * view-events in the realm read; it then sees personal data in the raw events (ADR 0015).
     */
    public function createEventStoreHttpClient(
        KeycloakClientConfig $config,
        ClientInterface $httpClient,
        RequestFactoryInterface $requestFactory,
        StreamFactoryInterface $streamFactory,
        CacheItemPoolInterface|CacheInterface|null $cache = null,
    ): EventStoreHttpClientInterface {
        $httpCore = new KeycloakHttpCore(
            baseUrl: $config->getBaseUrl(),
            httpClient: $httpClient,
            requestFactory: $requestFactory,
            streamFactory: $streamFactory,
        );

        return new EventStoreHttpClient(
            httpCore: $httpCore,
            accessTokenProvider: new ClientCredentialsTokenProvider(
                oidcInteractionHttpClient: new OidcInteractionHttpClient(httpCore: $httpCore),
                config: $config,
                cache: self::pool($cache),
            ),
        );
    }

    public function createForTest(): TestKeycloakHttpClient
    {
        return new TestKeycloakHttpClient();
    }

    /**
     * A PSR-16 cache is wrapped in SimpleCachePool; an object that is both is used as PSR-6.
     */
    private static function pool(
        CacheItemPoolInterface|CacheInterface|null $cache,
        ?LoggerInterface $logger = null,
    ): ?CacheItemPoolInterface {
        return $cache instanceof CacheItemPoolInterface || $cache === null
            ? $cache
            : new SimpleCachePool($cache, $logger);
    }
}
