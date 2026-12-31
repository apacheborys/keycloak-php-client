<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Http\Internal;

use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;

/** @internal not part of the public API */
final class LocationHeader
{
    /**
     * The id at the end of a 201's Location header (`…/users/{id}`), or null without one.
     */
    public static function uuid(string $locationHeader): ?UuidInterface
    {
        if (preg_match('/([0-9a-fA-F-]{36})$/', $locationHeader, $matches) !== 1 || !Uuid::isValid($matches[1])) {
            return null;
        }

        return Uuid::fromString($matches[1]);
    }
}
