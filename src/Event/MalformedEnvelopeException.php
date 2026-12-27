<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Event;

/** The body is not valid JSON, or a required envelope field is missing or has the wrong type. */
final class MalformedEnvelopeException extends EnvelopeException {}
