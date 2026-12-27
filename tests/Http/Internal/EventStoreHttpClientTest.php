<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Tests\Http\Internal;

use Apacheborys\KeycloakPhpClient\Cache\InMemoryCachePool;
use Apacheborys\KeycloakPhpClient\DTO\Request\Event\GetStoredEventsDto;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakAuthorizationException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakInvalidResponseException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakTransportException;
use Apacheborys\KeycloakPhpClient\Http\Internal\EventStoreHttpClient;
use Apacheborys\KeycloakPhpClient\Http\Internal\KeycloakHttpCore;
use Apacheborys\KeycloakPhpClient\Http\Internal\OidcInteractionHttpClient;
use Apacheborys\KeycloakPhpClient\Tests\Support\Http\SimpleRequestFactory;
use Apacheborys\KeycloakPhpClient\Tests\Support\Http\SimpleResponse;
use Apacheborys\KeycloakPhpClient\Tests\Support\Http\SimpleStream;
use Apacheborys\KeycloakPhpClient\Tests\Support\Http\SimpleStreamFactory;
use Apacheborys\KeycloakPhpClient\Tests\Support\JwtTestFactory;
use Apacheborys\KeycloakPhpClient\Token\ClientCredentialsTokenProvider;
use Apacheborys\KeycloakPhpClient\ValueObject\KeycloakClientConfig;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

final class EventStoreHttpClientTest extends TestCase
{
    /** @var list<RequestInterface> */
    private array $requests = [];

    public function testReadsUserEventsOldestFirstFromAMillisecondTime(): void
    {
        $client = $this->client(200, '[{"id":"e1","time":5,"type":"REGISTER"}]');

        $dto = new GetStoredEventsDto('my realm', 1_000, 100, 50, ['REGISTER', 'VERIFY_EMAIL']);
        $events = $client->getUserEvents($dto);

        self::assertSame([['id' => 'e1', 'time' => 5, 'type' => 'REGISTER']], $events);
        self::assertSame('GET', $this->requests[0]->getMethod());
        self::assertSame(
            'https://keycloak.example/admin/realms/my%20realm/events'
                . '?direction=asc&dateFrom=1000&first=100&max=50&type=REGISTER&type=VERIFY_EMAIL',
            (string) $this->requests[0]->getUri(),
        );
        self::assertStringStartsWith('Bearer ', $this->requests[0]->getHeaderLine('Authorization'));
    }

    public function testReadsAdminEventsByResourceType(): void
    {
        $client = $this->client(200, '[]');

        self::assertSame([], $client->getAdminEvents(new GetStoredEventsDto('demo', 0, 0, 10, ['USER'])));
        self::assertSame(
            'https://keycloak.example/admin/realms/demo/admin-events'
                . '?direction=asc&dateFrom=0&first=0&max=10&resourceTypes=USER',
            (string) $this->requests[0]->getUri(),
        );
    }

    public function testRefusesABodyThatIsNotAListOfEvents(): void
    {
        foreach (['{"id":"e1"}', '[1]', '["x"]'] as $body) {
            try {
                $this->client(200, $body)->getUserEvents(new GetStoredEventsDto('demo', 0));
                self::fail('expected a refusal of ' . $body);
            } catch (KeycloakInvalidResponseException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testKeepsStoredEventsOutOfTheExceptionOfABrokenAnswer(): void
    {
        try {
            $this->client(200, '{"id":"e1","ipAddress":"203.0.113.7","details":{"username":"ann"}}')
                ->getUserEvents(new GetStoredEventsDto('demo', 0));
            self::fail('expected a refusal');
        } catch (KeycloakInvalidResponseException $exception) {
            self::assertNull($exception->getContext()->getResponseBody());
            self::assertSame(200, $exception->getContext()->getStatusCode());
            self::assertSame('GET', $exception->getContext()->getMethod());
            self::assertStringNotContainsString('203.0.113.7', $exception->getMessage());
            self::assertNotNull($exception->getPrevious());
        }
    }

    public function testKeepsTheStatusOfARefusedQuery(): void
    {
        try {
            $this->client(400, '{"error":"Invalid value for \'Date(From)\', expected format is yyyy-MM-dd"}')
                ->getUserEvents(new GetStoredEventsDto('demo', 0));
            self::fail('expected a refusal');
        } catch (KeycloakTransportException $exception) {
            self::assertSame(400, $exception->getContext()->getStatusCode());
        }
    }

    public function testNeedsTheViewEventsRole(): void
    {
        $this->expectException(KeycloakAuthorizationException::class);
        $this->client(403, '{"error":"unknown_error"}')->getAdminEvents(new GetStoredEventsDto('demo', 0));
    }

    private function client(int $status, string $body): EventStoreHttpClient
    {
        $response = new SimpleResponse(statusCode: $status, body: new SimpleStream($body));
        $httpClient = new class ($this->requests, $response) implements ClientInterface {
            /**
             * @param list<RequestInterface> $requests
             */
            public function __construct(private array &$requests, private readonly ResponseInterface $response) {}

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->requests[] = $request;

                return $this->response;
            }
        };

        $httpCore = new KeycloakHttpCore(
            baseUrl: 'https://keycloak.example',
            httpClient: $httpClient,
            requestFactory: new SimpleRequestFactory(),
            streamFactory: new SimpleStreamFactory(),
        );
        $cache = new InMemoryCachePool();
        $item = $cache->getItem('keycloak.access_token.' . sha1('https://keycloak.example|master|backend'));
        $item->set(JwtTestFactory::buildJwtToken());
        $item->expiresAfter(3600);
        $cache->save($item);

        return new EventStoreHttpClient(
            httpCore: $httpCore,
            accessTokenProvider: new ClientCredentialsTokenProvider(
                oidcInteractionHttpClient: new OidcInteractionHttpClient(httpCore: $httpCore),
                config: new KeycloakClientConfig('https://keycloak.example', 'master', 'backend', 'secret'),
                cache: $cache,
            ),
        );
    }
}
