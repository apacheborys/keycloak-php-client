<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Event;

use Override;

/** The user verified their email address. */
final readonly class UserEmailVerified extends KeycloakEvent
{
    public const string TYPE = 'user.email_verified';

    #[Override]
    public function getType(): string
    {
        return self::TYPE;
    }
}
