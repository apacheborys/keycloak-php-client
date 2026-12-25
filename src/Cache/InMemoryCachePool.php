<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Cache;

use Override;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;

/**
 * Process-local fallback when no cache pool is configured. It lives as long as the client object:
 * useful in long-running workers, one request under PHP-FPM (ADR 0008 rule 7).
 *
 * @internal
 */
final class InMemoryCachePool implements CacheItemPoolInterface
{
    /** @var array<string, InMemoryCacheItem> */
    private array $items = [];

    #[Override]
    public function getItem(string $key): CacheItemInterface
    {
        $item = $this->items[$key] ?? null;

        return $item !== null && $item->isHit() ? clone $item : new InMemoryCacheItem($key);
    }

    /**
     * @return array<string, CacheItemInterface>
     */
    #[Override]
    public function getItems(array $keys = []): iterable
    {
        $items = [];
        foreach ($keys as $key) {
            $items[$key] = $this->getItem($key);
        }

        return $items;
    }

    #[Override]
    public function hasItem(string $key): bool
    {
        return isset($this->items[$key]) && $this->items[$key]->isHit();
    }

    #[Override]
    public function clear(): bool
    {
        $this->items = [];

        return true;
    }

    #[Override]
    public function deleteItem(string $key): bool
    {
        unset($this->items[$key]);

        return true;
    }

    #[Override]
    public function deleteItems(array $keys): bool
    {
        foreach ($keys as $key) {
            unset($this->items[$key]);
        }

        return true;
    }

    #[Override]
    public function save(CacheItemInterface $item): bool
    {
        if (!$item instanceof InMemoryCacheItem) {
            return false;
        }

        $this->items[$item->getKey()] = clone $item;

        return true;
    }

    #[Override]
    public function saveDeferred(CacheItemInterface $item): bool
    {
        return $this->save($item);
    }

    #[Override]
    public function commit(): bool
    {
        return true;
    }
}
