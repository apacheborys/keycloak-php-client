<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Event;

use Override;

/** Brute-force protection disabled the user, for a while or until an administrator acts. */
final readonly class UserLocked extends KeycloakEvent
{
    public const string TYPE = 'user.locked';

    #[Override]
    public function getType(): string
    {
        return self::TYPE;
    }
}
