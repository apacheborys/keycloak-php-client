<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Event;

use Override;

/** The user joined or left a group. */
final readonly class UserGroupsChanged extends KeycloakEvent
{
    public const string TYPE = 'user.groups_changed';

    #[Override]
    public function getType(): string
    {
        return self::TYPE;
    }
}
