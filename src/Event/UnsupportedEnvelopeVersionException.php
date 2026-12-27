<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Event;

/** The envelope's specversion is not one this library reads (only "1" so far). */
final class UnsupportedEnvelopeVersionException extends EnvelopeException
{
    public function __construct(private readonly string $specVersion)
    {
        parent::__construct('Unsupported envelope specversion: ' . substr($specVersion, 0, 16));
    }

    public function getSpecVersion(): string
    {
        return $this->specVersion;
    }
}
