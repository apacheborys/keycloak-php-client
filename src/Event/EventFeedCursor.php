<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Event;

use DateTimeInterface;
use InvalidArgumentException;

/**
 * Where KeycloakEventFeed stopped: the time of the newest event read, and the ids it read within the overlap
 * before that time, so that re-reading the overlap does not give an event twice. Store it between runs with
 * toArray() and fromArray(); it holds ids and times only.
 */
final readonly class EventFeedCursor
{
    /**
     * @param array<string, int> $seen event id => time in epoch milliseconds
     */
    public function __construct(
        private int $timeMs,
        private array $seen = [],
    ) {
        if ($timeMs < 0) {
            throw new InvalidArgumentException('The cursor time must not be negative.');
        }
    }

    /** From the oldest event Keycloak still stores. */
    public static function fromTheStart(): self
    {
        return new self(0);
    }

    /** From a point in time, for example now, to skip what happened before the consumer existed. */
    public static function since(DateTimeInterface $time): self
    {
        return new self(max(0, (int) $time->format('Uv')));
    }

    /**
     * @param array<mixed> $data what toArray() returned
     */
    public static function fromArray(array $data): self
    {
        $time = $data['time'] ?? null;
        $seen = $data['seen'] ?? [];
        if (!is_int($time) || !is_array($seen)) {
            throw new InvalidArgumentException('Not a stored event feed cursor.');
        }

        $ids = [];
        foreach ($seen as $id => $seenAt) {
            if (!is_string($id) || !is_int($seenAt)) {
                throw new InvalidArgumentException('Not a stored event feed cursor.');
            }

            $ids[$id] = $seenAt;
        }

        return new self($time, $ids);
    }

    /**
     * @return array{time: int, seen: array<string, int>}
     */
    public function toArray(): array
    {
        return ['time' => $this->timeMs, 'seen' => $this->seen];
    }

    /** The time of the newest event read, in epoch milliseconds. */
    public function getTimeMs(): int
    {
        return $this->timeMs;
    }

    /**
     * @return array<string, int>
     */
    public function getSeen(): array
    {
        return $this->seen;
    }
}
