<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Tests\E2E\Support;

use RuntimeException;

/**
 * The target realm is configured in a way the suite cannot work with, and no change to the library
 * would help. Callers turn this into a skip with the message, rather than a failure.
 */
final class E2EUnsupportedRealmException extends RuntimeException
{
}
