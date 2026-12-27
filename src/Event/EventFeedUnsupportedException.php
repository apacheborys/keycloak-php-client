<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Event;

use RuntimeException;
use Throwable;

/**
 * This Keycloak cannot serve the feed: it needs event ids, a millisecond dateFrom and direction=asc in its
 * events API, found in Keycloak 26.8 and missing in 26.0. Use the full reconcile instead (ADR 0015).
 */
final class EventFeedUnsupportedException extends RuntimeException
{
    public function __construct(string $detail, ?Throwable $previous = null)
    {
        parent::__construct(
            'This Keycloak does not support the stored event feed (' . $detail . '): it needs event ids, a '
            . 'millisecond dateFrom and direction=asc, as in Keycloak 26.8. Use the full reconcile instead.',
            0,
            $previous,
        );
    }
}
