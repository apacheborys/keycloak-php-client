<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Event;

use Override;

/** A user was registered or created by an administrator. */
final readonly class UserCreated extends KeycloakEvent
{
    public const string TYPE = 'user.created';

    #[Override]
    public function getType(): string
    {
        return self::TYPE;
    }
}
