<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Tests\Support\Event;

use Apacheborys\KeycloakPhpClient\DTO\Request\Event\GetStoredEventsDto;
use Apacheborys\KeycloakPhpClient\Http\EventStoreHttpClientInterface;
use Override;

/**
 * Keycloak 26.8's stored events API in memory: dateFrom in milliseconds (inclusive), oldest first, first/max
 * paging, and the type filter. Records each query.
 */
final class InMemoryEventStore implements EventStoreHttpClientInterface
{
    /** @var list<array<string, mixed>> */
    public array $userEvents = [];

    /** @var list<array<string, mixed>> */
    public array $adminEvents = [];

    /** @var list<string> */
    public array $queries = [];

    /**
     * @param array<string, mixed> $extra
     */
    public function addUser(string $id, int $time, string $type = 'REGISTER', array $extra = []): void
    {
        $event = ['id' => $id, 'time' => $time, 'type' => $type, 'realmId' => 'rid',
            'userId' => 'u-' . $id, 'ipAddress' => '203.0.113.7'];
        foreach ($extra as $key => $value) {
            $event[$key] = $value;
        }

        $this->userEvents[] = $event;
    }

    public function addAdmin(string $id, int $time, string $operation = 'CREATE', string $resource = 'USER'): void
    {
        $this->adminEvents[] = ['id' => $id, 'time' => $time, 'realmId' => 'rid', 'operationType' => $operation,
            'resourceType' => $resource, 'resourcePath' => 'users/u-' . $id];
    }

    #[Override]
    public function getUserEvents(GetStoredEventsDto $dto): array
    {
        return $this->page('user', $this->userEvents, $dto->getQuery('type'), 'type');
    }

    #[Override]
    public function getAdminEvents(GetStoredEventsDto $dto): array
    {
        return $this->page('admin', $this->adminEvents, $dto->getQuery('resourceTypes'), 'resourceType');
    }

    /**
     * @param list<array<string, mixed>> $events
     *
     * @return list<array<mixed>>
     */
    private function page(string $kind, array $events, string $query, string $typeField): array
    {
        $this->queries[] = $kind . ' ' . $query;
        $from = 0;
        $first = 0;
        $max = 100;
        $types = [];
        foreach (explode('&', $query) as $pair) {
            [$key, $value] = explode('=', $pair, 2);
            match ($key) {
                'dateFrom' => $from = (int) $value,
                'first' => $first = (int) $value,
                'max' => $max = (int) $value,
                'type', 'resourceTypes' => $types[] = $value,
                default => null,
            };
        }

        $matching = array_values(array_filter(
            $events,
            static fn(array $e): bool => $e['time'] >= $from
                && ($types === [] || in_array($e[$typeField], $types, true)),
        ));
        usort($matching, static fn(array $a, array $b): int => $a['time'] <=> $b['time']);

        return array_slice($matching, $first, $max);
    }
}
