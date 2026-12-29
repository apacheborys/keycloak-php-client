<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Cache;

use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;
use Override;
use Psr\Cache\CacheItemInterface;

/**
 * An item of SimpleCachePool. It keeps the expiry as a point in time; the pool turns it into a PSR-16 TTL when
 * the item is saved.
 *
 * @internal
 */
final class SimpleCacheItem implements CacheItemInterface
{
    private ?DateTimeImmutable $expiresAt = null;

    public function __construct(
        private readonly string $key,
        private mixed $value = null,
        private readonly bool $hit = false,
    ) {}

    #[Override]
    public function getKey(): string
    {
        return $this->key;
    }

    #[Override]
    public function get(): mixed
    {
        return $this->hit ? $this->value : null;
    }

    #[Override]
    public function isHit(): bool
    {
        return $this->hit;
    }

    #[Override]
    public function set(mixed $value): static
    {
        $this->value = $value;

        return $this;
    }

    #[Override]
    public function expiresAt(?DateTimeInterface $expiration): static
    {
        $this->expiresAt = $expiration === null ? null : DateTimeImmutable::createFromInterface($expiration);

        return $this;
    }

    #[Override]
    public function expiresAfter(int|DateInterval|null $time): static
    {
        $this->expiresAt = match (true) {
            $time === null => null,
            $time instanceof DateInterval => new DateTimeImmutable()->add($time),
            default => new DateTimeImmutable()->modify(sprintf('%+d seconds', $time)),
        };

        return $this;
    }

    /**
     * @return array{mixed, DateTimeImmutable|null}
     */
    public function toStore(): array
    {
        return [$this->value, $this->expiresAt];
    }
}
