<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Event;

/** Where an event came from in Keycloak, for debugging. */
final readonly class EventOrigin
{
    /**
     * @param string $keycloakType Keycloak's event type (UPDATE_PROFILE), or OPERATION:RESOURCE for admin events
     */
    public function __construct(
        private EventOriginKind $kind,
        private string $keycloakType,
    ) {}

    public function getKind(): EventOriginKind
    {
        return $this->kind;
    }

    public function getKeycloakType(): string
    {
        return $this->keycloakType;
    }
}
