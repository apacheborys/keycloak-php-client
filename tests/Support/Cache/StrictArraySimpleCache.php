<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Tests\Support\Cache;

use DateInterval;
use InvalidArgumentException;
use Override;
use Psr\SimpleCache\CacheInterface;

/**
 * A PSR-16 cache that refuses what PSR-16 does not guarantee (keys over 64 characters or with `{}()/\@:`), and
 * records the TTL of each write.
 */
final class StrictArraySimpleCache implements CacheInterface
{
    /** @var array<string, mixed> */
    public array $values = [];

    /** @var array<string, int|null> */
    public array $ttls = [];

    #[Override]
    public function get(string $key, mixed $default = null): mixed
    {
        self::check($key);

        return array_key_exists($key, $this->values) ? $this->values[$key] : $default;
    }

    #[Override]
    public function set(string $key, mixed $value, int|DateInterval|null $ttl = null): bool
    {
        self::check($key);
        if ($ttl instanceof DateInterval) {
            throw new InvalidArgumentException('The pool passes whole seconds.');
        }

        $this->values[$key] = $value;
        $this->ttls[$key] = $ttl;

        return true;
    }

    #[Override]
    public function delete(string $key): bool
    {
        self::check($key);
        unset($this->values[$key], $this->ttls[$key]);

        return true;
    }

    #[Override]
    public function clear(): bool
    {
        $this->values = [];

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    #[Override]
    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        $values = [];
        foreach ($keys as $key) {
            $values[$key] = $this->get($key, $default);
        }

        return $values;
    }

    /**
     * @param iterable<mixed, mixed> $values
     */
    #[Override]
    public function setMultiple(iterable $values, int|DateInterval|null $ttl = null): bool
    {
        foreach ($values as $key => $value) {
            $this->set(is_string($key) ? $key : '', $value, $ttl);
        }

        return true;
    }

    #[Override]
    public function deleteMultiple(iterable $keys): bool
    {
        foreach ($keys as $key) {
            $this->delete($key);
        }

        return true;
    }

    #[Override]
    public function has(string $key): bool
    {
        return array_key_exists($key, $this->values);
    }

    private static function check(string $key): void
    {
        if ($key === '' || strlen($key) > 64 || strpbrk($key, '{}()/\@:') !== false) {
            throw new InvalidSimpleCacheKey(sprintf('Key "%s" is not a portable PSR-16 key.', $key));
        }
    }
}
