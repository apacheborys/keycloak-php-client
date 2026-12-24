<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Cache;

use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;
use Override;
use Psr\Cache\CacheItemInterface;

/**
 * @internal
 */
final class InMemoryCacheItem implements CacheItemInterface
{
    private mixed $value = null;
    private bool $hit = false;
    private ?DateTimeImmutable $expiresAt = null;

    public function __construct(private readonly string $key)
    {
    }

    #[Override]
    public function getKey(): string
    {
        return $this->key;
    }

    #[Override]
    public function get(): mixed
    {
        return $this->isHit() ? $this->value : null;
    }

    #[Override]
    public function isHit(): bool
    {
        return $this->hit && ($this->expiresAt === null || $this->expiresAt > new DateTimeImmutable());
    }

    #[Override]
    public function set(mixed $value): static
    {
        $this->value = $value;
        $this->hit = true;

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
}
