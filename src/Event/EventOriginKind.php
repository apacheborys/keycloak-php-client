<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Event;

/** Whether Keycloak recorded the change as a user event (the user acted) or an admin event. */
enum EventOriginKind: string
{
    case User = 'user';
    case Admin = 'admin';
}
