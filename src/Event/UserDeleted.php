<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Event;

use Override;

/** The user deleted their account or was deleted by an administrator. */
final readonly class UserDeleted extends KeycloakEvent
{
    public const string TYPE = 'user.deleted';

    #[Override]
    public function getType(): string
    {
        return self::TYPE;
    }
}
