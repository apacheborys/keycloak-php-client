<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Event;

use DateTimeImmutable;

/**
 * One Keycloak event about a user, from envelope v1 (keycloak-event-delivery docs/envelope-v1.json).
 * It holds ids and field names only: read current values from the Admin API when needed.
 * The id is Keycloak's own event id, the same by push and by the feed: deduplicate on it.
 */
abstract readonly class KeycloakEvent
{
    public function __construct(
        private string $id,
        private string $realm,
        private DateTimeImmutable $occurredAt,
        private ?string $userId,
        private EventOrigin $origin,
    ) {}

    /** The envelope type, for example user.created. */
    abstract public function getType(): string;

    public function getId(): string
    {
        return $this->id;
    }

    /** The realm name. */
    public function getRealm(): string
    {
        return $this->realm;
    }

    /** When Keycloak recorded the event, in UTC with milliseconds. */
    public function getOccurredAt(): DateTimeImmutable
    {
        return $this->occurredAt;
    }

    /** The user the event is about; null only if Keycloak gave none. */
    public function getUserId(): ?string
    {
        return $this->userId;
    }

    public function getOrigin(): EventOrigin
    {
        return $this->origin;
    }
}
