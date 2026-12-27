<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\DTO\Request\Event;

use InvalidArgumentException;

/**
 * One page of Keycloak's stored events, oldest first, from a time in epoch milliseconds (Keycloak 26.8 and
 * later understand milliseconds and direction=asc; older versions refuse the request with 400).
 */
final readonly class GetStoredEventsDto
{
    /**
     * @param list<string> $types user event types (type=…) or admin resource types (resourceTypes=…); empty = all
     */
    public function __construct(
        private string $realm,
        private int $dateFromMs,
        private int $first = 0,
        private int $max = 100,
        private array $types = [],
    ) {
        if ($realm === '' || $dateFromMs < 0 || $first < 0 || $max < 1) {
            throw new InvalidArgumentException(
                'A realm, a time from 0, an offset from 0 and a page size from 1 are required.',
            );
        }
    }

    public function getRealm(): string
    {
        return $this->realm;
    }

    public function getDateFromMs(): int
    {
        return $this->dateFromMs;
    }

    /** The same query, one page further. */
    public function nextPage(): self
    {
        return new self($this->realm, $this->dateFromMs, $this->first + $this->max, $this->max, $this->types);
    }

    /**
     * @param string $typeParameter "type" for user events, "resourceTypes" for admin events
     */
    public function getQuery(string $typeParameter): string
    {
        $query = sprintf('direction=asc&dateFrom=%d&first=%d&max=%d', $this->dateFromMs, $this->first, $this->max);
        foreach ($this->types as $type) {
            $query .= '&' . $typeParameter . '=' . rawurlencode($type);
        }

        return $query;
    }
}
