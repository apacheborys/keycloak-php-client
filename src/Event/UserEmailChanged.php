<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Event;

use Override;

/** The user changed their email address. */
final readonly class UserEmailChanged extends KeycloakEvent
{
    public const string TYPE = 'user.email_changed';

    #[Override]
    public function getType(): string
    {
        return self::TYPE;
    }
}
