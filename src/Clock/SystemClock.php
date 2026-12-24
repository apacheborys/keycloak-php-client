<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Clock;

use DateTimeImmutable;
use Override;
use Psr\Clock\ClockInterface;

/**
 * @internal used when no PSR-20 clock is given
 */
final readonly class SystemClock implements ClockInterface
{
    #[Override]
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable();
    }
}
