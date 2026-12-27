<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Event;

use Override;

/** The user's password was changed, by the user or reset by an administrator. */
final readonly class UserPasswordChanged extends KeycloakEvent
{
    public const string TYPE = 'user.password_changed';

    #[Override]
    public function getType(): string
    {
        return self::TYPE;
    }
}
