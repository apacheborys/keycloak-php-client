<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Http;

use Apacheborys\KeycloakPhpClient\DTO\Request\Event\GetStoredEventsDto;

/**
 * Keycloak's stored events through its Admin API. The client needs the realm-management role view-events.
 * The items are returned as Keycloak sends them, with their personal data: pass them to StoredEventMapper
 * and keep nothing else.
 */
interface EventStoreHttpClientInterface
{
    /**
     * GET /admin/realms/{realm}/events
     *
     * @return list<array<mixed>>
     */
    public function getUserEvents(GetStoredEventsDto $dto): array;

    /**
     * GET /admin/realms/{realm}/admin-events
     *
     * @return list<array<mixed>>
     */
    public function getAdminEvents(GetStoredEventsDto $dto): array;
}
