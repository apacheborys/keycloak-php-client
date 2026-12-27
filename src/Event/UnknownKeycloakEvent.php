<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Event;

use DateTimeImmutable;
use Override;

/** An envelope type this version of the library does not know. Ignore it, or upgrade to handle it. */
final readonly class UnknownKeycloakEvent extends KeycloakEvent
{
    public function __construct(
        private string $type,
        string $id,
        string $realm,
        DateTimeImmutable $occurredAt,
        ?string $userId,
        EventOrigin $origin,
    ) {
        parent::__construct($id, $realm, $occurredAt, $userId, $origin);
    }

    #[Override]
    public function getType(): string
    {
        return $this->type;
    }
}
