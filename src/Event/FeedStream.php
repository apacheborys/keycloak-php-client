<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Event;

/**
 * @internal what KeycloakEventFeed read of one kind of stored events
 */
final class FeedStream
{
    /** @var array<string, array{int, array<mixed>}> id => time, raw event */
    public array $events = [];

    public bool $truncated = false;

    public function __construct(public int $lastTimeMs) {}
}
