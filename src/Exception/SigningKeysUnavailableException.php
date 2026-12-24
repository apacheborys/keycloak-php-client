<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Exception;

use RuntimeException;

/**
 * No signing-key set can be trusted for the realm: it could not be fetched, and the last good set,
 * if any, is past its grace period (ADR 0008 rule 3).
 */
final class SigningKeysUnavailableException extends RuntimeException
{
}
