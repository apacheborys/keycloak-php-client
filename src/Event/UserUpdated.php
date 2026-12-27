<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Event;

use DateTimeImmutable;
use Override;

/** The user's profile changed: by the user (with the changed field names) or by an administrator (without). */
final readonly class UserUpdated extends KeycloakEvent
{
    public const string TYPE = 'user.updated';

    /**
     * @param list<string> $changes
     */
    public function __construct(
        string $id,
        string $realm,
        DateTimeImmutable $occurredAt,
        ?string $userId,
        EventOrigin $origin,
        private array $changes = [],
    ) {
        parent::__construct($id, $realm, $occurredAt, $userId, $origin);
    }

    #[Override]
    public function getType(): string
    {
        return self::TYPE;
    }

    /**
     * The names of the changed fields (email, firstName, lastName, or an attribute name). Empty when Keycloak
     * did not say, as for admin updates, or when the envelope was too large to carry them.
     *
     * @return list<string>
     */
    public function getChanges(): array
    {
        return $this->changes;
    }
}
