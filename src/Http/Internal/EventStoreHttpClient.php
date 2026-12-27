<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Http\Internal;

use Apacheborys\KeycloakPhpClient\DTO\Request\Event\GetStoredEventsDto;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakErrorContext;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakInvalidResponseException;
use Apacheborys\KeycloakPhpClient\Http\EventStoreHttpClientInterface;
use Apacheborys\KeycloakPhpClient\Token\AccessTokenProviderInterface;
use Override;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use UnexpectedValueException;

/** @internal not part of the public API */
final readonly class EventStoreHttpClient implements EventStoreHttpClientInterface
{
    public function __construct(
        private KeycloakHttpCore $httpCore,
        private AccessTokenProviderInterface $accessTokenProvider,
    ) {}

    #[Override]
    public function getUserEvents(GetStoredEventsDto $dto): array
    {
        return $this->get('/events', $dto->getRealm(), $dto->getQuery('type'));
    }

    #[Override]
    public function getAdminEvents(GetStoredEventsDto $dto): array
    {
        return $this->get('/admin-events', $dto->getRealm(), $dto->getQuery('resourceTypes'));
    }

    /**
     * @return list<array<mixed>>
     */
    private function get(string $resource, string $realm, string $query): array
    {
        $token = $this->accessTokenProvider->getAccessToken();
        $request = $this->httpCore->createRequest(
            method: 'GET',
            endpoint: $this->httpCore->buildEndpoint(
                path: '/admin/realms/' . rawurlencode($realm) . $resource,
                query: $query,
            ),
            headers: ['Authorization' => 'Bearer ' . $token->getRawToken()],
        );

        try {
            return $this->map($request, $this->httpCore->sendRequest(request: $request));
        } catch (KeycloakInvalidResponseException $exception) {
            // A successful answer holds stored events with personal data: keep its body out of the exception.
            $context = $exception->getContext();

            throw new KeycloakInvalidResponseException(
                new KeycloakErrorContext($context->getMethod(), $context->getUri(), $context->getStatusCode()),
                $exception->getPrevious(),
            );
        }
    }

    /**
     * @return list<array<mixed>>
     */
    private function map(RequestInterface $request, ResponseInterface $response): array
    {
        return $this->httpCore->mapJsonResponse(
            request: $request,
            response: $response,
            mapper: static function (array $data): array {
                if (!array_is_list($data)) {
                    throw new UnexpectedValueException('Expected a JSON array of events.');
                }

                $events = [];
                foreach ($data as $event) {
                    if (!is_array($event)) {
                        throw new UnexpectedValueException('Expected a JSON array of events.');
                    }

                    $events[] = $event;
                }

                return $events;
            },
        );
    }
}
