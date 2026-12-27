<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Tests\Http;

use Apacheborys\KeycloakPhpClient\Http\Internal\EventStoreHttpClient;
use Apacheborys\KeycloakPhpClient\Http\KeycloakHttpClient;
use Apacheborys\KeycloakPhpClient\Http\KeycloakHttpClientFactory;
use Apacheborys\KeycloakPhpClient\Token\ClientCredentialsTokenProvider;
use Apacheborys\KeycloakPhpClient\ValueObject\KeycloakClientConfig;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;

final class KeycloakHttpClientFactoryTest extends TestCase
{
    public function testCreateReturnsFacadeClient(): void
    {
        $factory = new KeycloakHttpClientFactory();
        $config = new KeycloakClientConfig(
            baseUrl: 'http://localhost:8080',
            clientRealm: 'master',
            clientId: 'backend',
            clientSecret: 'secret',
        );

        $client = $factory->create(
            config: $config,
            httpClient: self::createStub(ClientInterface::class),
            requestFactory: self::createStub(RequestFactoryInterface::class),
            streamFactory: self::createStub(StreamFactoryInterface::class),
        );

        self::assertInstanceOf(KeycloakHttpClient::class, $client);
    }

    public function testCreateEventStoreHttpClient(): void
    {
        $client = new KeycloakHttpClientFactory()->createEventStoreHttpClient(
            config: new KeycloakClientConfig('http://localhost:8080', 'demo', 'events-reader', 'secret'),
            httpClient: self::createStub(ClientInterface::class),
            requestFactory: self::createStub(RequestFactoryInterface::class),
            streamFactory: self::createStub(StreamFactoryInterface::class),
        );

        self::assertInstanceOf(EventStoreHttpClient::class, $client);
    }

    public function testCreateForTestReturnsTestClient(): void
    {
        $factory = new KeycloakHttpClientFactory();

        self::assertSame([], $factory->createForTest()->getCalls(), 'a new test client has recorded nothing');
    }

    public function testCreateClientCredentialsTokenProviderReturnsPublicProvider(): void
    {
        $factory = new KeycloakHttpClientFactory();
        $config = new KeycloakClientConfig(
            baseUrl: 'http://localhost:8080',
            clientRealm: 'master',
            clientId: 'backend',
            clientSecret: 'secret',
        );

        $provider = $factory->createClientCredentialsTokenProvider(
            config: $config,
            httpClient: self::createStub(ClientInterface::class),
            requestFactory: self::createStub(RequestFactoryInterface::class),
            streamFactory: self::createStub(StreamFactoryInterface::class),
        );

        self::assertInstanceOf(ClientCredentialsTokenProvider::class, $provider);
    }
}
