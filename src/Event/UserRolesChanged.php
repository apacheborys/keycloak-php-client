<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Event;

use Override;

/** A realm or client role was granted to the user or taken away. */
final readonly class UserRolesChanged extends KeycloakEvent
{
    public const string TYPE = 'user.roles_changed';

    #[Override]
    public function getType(): string
    {
        return self::TYPE;
    }
}
