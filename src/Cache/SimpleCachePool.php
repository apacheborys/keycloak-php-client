<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Cache;

use Closure;
use DateTimeImmutable;
use Override;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;
use stdClass;
use Throwable;

/**
 * A PSR-6 pool over a PSR-16 cache, so apps whose cache is PSR-16 (Laravel, Yii3) can give it to the client and
 * to keycloak-bridge-core (keycloak-cluster TDD-006 §4.2).
 *
 * - A cached null or false stays a hit: misses are told apart by an object only this pool knows.
 * - PSR-16 guarantees keys of 64 characters without `{}()/\@:`. A longer key, one with such a character, or one
 *   that starts with `kc.` is stored as `kc.` + xxh128 of the key. Other keys are stored unchanged.
 * - saveDeferred() writes at once, as PSR-6 allows.
 * - clear() is refused (returns false): it would empty the app's whole cache, not only the client's keys.
 * - A failing store (Redis down) does not fail the caller: a read is a miss and a write returns false, logged as a
 *   warning, so the client fetches from Keycloak again, as symfony/cache's adapters do.
 */
final readonly class SimpleCachePool implements CacheItemPoolInterface
{
    private const int MAX_KEY_LENGTH = 64;
    private const string HASHED_PREFIX = 'kc.';
    private const string RESERVED = '{}()/\@:';

    private stdClass $miss;

    public function __construct(private CacheInterface $cache, private ?LoggerInterface $logger = null)
    {
        $this->miss = new stdClass();
    }

    /**
     * The key the PSR-16 cache stores for a pool key.
     */
    public static function storeKey(string $key): string
    {
        $plain = $key !== ''
            && strlen($key) <= self::MAX_KEY_LENGTH
            && strpbrk($key, self::RESERVED) === false
            && !str_starts_with($key, self::HASHED_PREFIX);

        return $plain ? $key : self::HASHED_PREFIX . hash('xxh128', $key);
    }

    #[Override]
    public function getItem(string $key): CacheItemInterface
    {
        try {
            $value = $this->cache->get(self::storeKey($key), $this->miss);
        } catch (Throwable $exception) {
            $this->failed('read', $exception);
            $value = $this->miss;
        }

        return $value === $this->miss ? new SimpleCacheItem($key) : new SimpleCacheItem($key, $value, true);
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
        return $this->getItem($key)->isHit();
    }

    #[Override]
    public function clear(): bool
    {
        return false;
    }

    #[Override]
    public function deleteItem(string $key): bool
    {
        return $this->attempt('delete', fn(): bool => $this->cache->delete(self::storeKey($key)));
    }

    #[Override]
    public function deleteItems(array $keys): bool
    {
        $storeKeys = array_map(self::storeKey(...), array_values($keys));

        return $this->attempt('delete', fn(): bool => $this->cache->deleteMultiple($storeKeys));
    }

    #[Override]
    public function save(CacheItemInterface $item): bool
    {
        if (!$item instanceof SimpleCacheItem) {
            return false;
        }

        [$value, $expiresAt] = $item->toStore();
        $storeKey = self::storeKey($item->getKey());
        if ($expiresAt === null) {
            return $this->attempt('write', fn(): bool => $this->cache->set($storeKey, $value));
        }

        $ttl = (int) ceil((float) $expiresAt->format('U.u') - (float) new DateTimeImmutable()->format('U.u'));
        if ($ttl <= 0) {
            return $this->attempt('delete', fn(): bool => $this->cache->delete($storeKey));
        }

        return $this->attempt('write', fn(): bool => $this->cache->set($storeKey, $value, $ttl));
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

    /**
     * @param Closure(): bool $operation
     */
    private function attempt(string $name, Closure $operation): bool
    {
        try {
            return $operation();
        } catch (Throwable $exception) {
            $this->failed($name, $exception);

            return false;
        }
    }

    private function failed(string $operation, Throwable $exception): void
    {
        // The message is not logged: a store's message can carry its connection string.
        $this->logger?->warning('Keycloak client cache {operation} failed: {class}', [
            'operation' => $operation,
            'class' => $exception::class,
        ]);
    }
}
