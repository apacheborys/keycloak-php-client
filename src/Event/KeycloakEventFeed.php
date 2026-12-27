<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Event;

use Apacheborys\KeycloakPhpClient\DTO\Request\Event\GetStoredEventsDto;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakTransportException;
use Apacheborys\KeycloakPhpClient\Http\EventStoreHttpClientInterface;
use InvalidArgumentException;

/**
 * Reads Keycloak's stored user and admin events from a cursor, oldest first, as envelope-v1 events (ADR 0015):
 * the catch-up path for a consumer that missed webhook deliveries.
 *
 * - Each read starts an overlap (60 s by default) before the cursor, because a request's transaction may commit
 *   after newer events were stored. Ids already read in the overlap are skipped; the cursor keeps only those.
 * - An event that commits later than the overlap is missed; the full reconcile covers that.
 * - Event ids are Keycloak's, the same as by push: deduplicate on them when both paths are used.
 *
 * The realm must store events, with the mapped types and an expiration; the client needs view-events.
 */
final readonly class KeycloakEventFeed
{
    public const int DEFAULT_OVERLAP_MS = 60_000;
    public const int DEFAULT_PAGE_SIZE = 100;
    public const int DEFAULT_LIMIT = 500;

    private StoredEventMapper $mapper;
    private EnvelopeParser $parser;

    public function __construct(
        private EventStoreHttpClientInterface $eventStore,
        private int $overlapMs = self::DEFAULT_OVERLAP_MS,
        private int $pageSize = self::DEFAULT_PAGE_SIZE,
    ) {
        if ($overlapMs < 0 || $pageSize < 1) {
            throw new InvalidArgumentException(
                'The overlap must not be negative and the page size must be at least 1.',
            );
        }

        $this->mapper = new StoredEventMapper();
        $this->parser = new EnvelopeParser();
    }

    /**
     * @param int $limit at most this many new stored events of each kind (user, admin) are read; hasMore() says
     *                   whether to read again
     *
     * @throws EventFeedUnsupportedException when this Keycloak lacks the API the feed needs
     */
    public function read(string $realm, EventFeedCursor $cursor, int $limit = self::DEFAULT_LIMIT): EventFeedPage
    {
        if ($limit < 1) {
            throw new InvalidArgumentException('The limit must be at least 1.');
        }

        $from = max(0, $cursor->getTimeMs() - $this->overlapMs);
        $seen = $cursor->getSeen();

        $user = $this->stream(
            fn(GetStoredEventsDto $dto): array => $this->eventStore->getUserEvents($dto),
            new GetStoredEventsDto($realm, $from, 0, $this->pageSize, array_keys(StoredEventMapper::USER_EVENT_TYPES)),
            $seen,
            $limit,
        );
        $admin = $this->stream(
            fn(GetStoredEventsDto $dto): array => $this->eventStore->getAdminEvents($dto),
            new GetStoredEventsDto($realm, $from, 0, $this->pageSize, StoredEventMapper::ADMIN_RESOURCE_TYPES),
            $seen,
            $limit,
        );

        // A stream cut short at its limit is complete only up to the last time it read.
        $cut = PHP_INT_MAX;
        foreach ([$user, $admin] as $stream) {
            if ($stream->truncated) {
                $cut = min($cut, $stream->lastTimeMs);
            }
        }

        $read = [];
        foreach ([[EventOriginKind::User, $user], [EventOriginKind::Admin, $admin]] as [$kind, $stream]) {
            foreach ($stream->events as $id => [$time, $event]) {
                if ($time <= $cut) {
                    $read[] = [(string) $id, $time, $kind, $event];
                }
            }
        }

        usort($read, static fn(array $a, array $b): int => [$a[1], $a[0]] <=> [$b[1], $b[0]]);

        $events = [];
        $time = $cursor->getTimeMs();
        foreach ($read as [$id, $eventTime, $kind, $event]) {
            $seen[$id] = $eventTime;
            $time = max($time, $eventTime);
            $envelope = $kind === EventOriginKind::User
                ? $this->mapper->mapUserEvent($event, $realm)
                : $this->mapper->mapAdminEvent($event, $realm);
            if ($envelope !== null) {
                $events[] = $this->parser->fromArray($envelope);
            }
        }

        $floor = $time - $this->overlapMs;

        return new EventFeedPage(
            $events,
            new EventFeedCursor($time, array_filter($seen, static fn(int $at): bool => $at >= $floor)),
            $user->truncated || $admin->truncated,
        );
    }

    /**
     * Pages one kind of stored events until $limit events not in $seen are read, or the store is exhausted.
     *
     * @param callable(GetStoredEventsDto): list<array<mixed>> $fetch
     * @param array<string, int> $seen
     */
    private function stream(callable $fetch, GetStoredEventsDto $first, array $seen, int $limit): FeedStream
    {
        $stream = new FeedStream($first->getDateFromMs());
        $dto = $first;
        $previousFirstId = null;
        while (true) {
            try {
                $page = $fetch($dto);
            } catch (KeycloakTransportException $exception) {
                if ($exception->getContext()->getStatusCode() === 400) {
                    throw new EventFeedUnsupportedException('it refused the query with 400', $exception);
                }

                throw $exception;
            }

            $firstId = $page[0]['id'] ?? null;
            if ($firstId !== null && $firstId === $previousFirstId) {
                throw new EventFeedUnsupportedException('it ignores the page offset');
            }

            $previousFirstId = $firstId;
            foreach ($page as $event) {
                $id = $event['id'] ?? null;
                $time = $event['time'] ?? null;
                if (!is_string($id) || $id === '') {
                    throw new EventFeedUnsupportedException('its events have no id');
                }

                if (!is_int($time) || $time < $stream->lastTimeMs) {
                    throw new EventFeedUnsupportedException('its events are not oldest first');
                }

                $stream->lastTimeMs = $time;
                // A page boundary can shift when an event commits late: the same id may come twice.
                if (!isset($seen[$id]) && !isset($stream->events[$id])) {
                    $stream->events[$id] = [$time, $event];
                }
            }

            if (count($page) < $this->pageSize) {
                return $stream;
            }

            if (count($stream->events) >= $limit) {
                $stream->truncated = true;

                return $stream;
            }

            $dto = $dto->nextPage();
        }
    }
}
