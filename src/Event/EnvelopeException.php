<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Event;

use RuntimeException;

/** The body is not an envelope this library can read. Answer 400: a retry would not help. */
abstract class EnvelopeException extends RuntimeException {}
