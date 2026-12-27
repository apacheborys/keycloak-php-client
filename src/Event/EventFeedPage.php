<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Event;

/** What one KeycloakEventFeed::read() call found. */
final readonly class EventFeedPage
{
    /**
     * @param list<KeycloakEvent> $events oldest first
     */
    public function __construct(
        private array $events,
        private EventFeedCursor $cursor,
        private bool $hasMore,
    ) {}

    /**
     * @return list<KeycloakEvent>
     */
    public function getEvents(): array
    {
        return $this->events;
    }

    /** Store it once the events are handled, and pass it to the next read. */
    public function getCursor(): EventFeedCursor
    {
        return $this->cursor;
    }

    /** True when the read stopped at its limit: read again with the new cursor. */
    public function hasMore(): bool
    {
        return $this->hasMore;
    }
}
