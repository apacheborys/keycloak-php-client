<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Tests\Cache;

use Apacheborys\KeycloakPhpClient\Cache\InMemoryCacheItem;
use Apacheborys\KeycloakPhpClient\Cache\SimpleCachePool;
use Apacheborys\KeycloakPhpClient\Tests\Support\Cache\StrictArraySimpleCache;
use Apacheborys\KeycloakPhpClient\Tests\Support\Log\CollectingLogger;
use DateInterval;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\SimpleCache\CacheInterface;
use RuntimeException;

final class SimpleCachePoolTest extends TestCase
{
    private StrictArraySimpleCache $store;
    private SimpleCachePool $pool;

    protected function setUp(): void
    {
        $this->store = new StrictArraySimpleCache();
        $this->pool = new SimpleCachePool($this->store);
    }

    public function testMissIsNotAHit(): void
    {
        $item = $this->pool->getItem('keycloak.realm_list.abc');

        self::assertFalse($item->isHit());
        self::assertNull($item->get());
        self::assertSame('keycloak.realm_list.abc', $item->getKey());
        self::assertFalse($this->pool->hasItem('keycloak.realm_list.abc'));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function storedValues(): iterable
    {
        yield 'null' => [null];
        yield 'false' => [false];
        yield 'empty string' => [''];
        yield 'array' => [['keys' => [1, 2]]];
    }

    #[DataProvider('storedValues')]
    public function testStoredValueIsAHitEvenWhenFalsy(mixed $value): void
    {
        $this->pool->save($this->pool->getItem('k')->set($value));

        $item = $this->pool->getItem('k');
        self::assertTrue($item->isHit());
        self::assertSame($value, $item->get());
        self::assertTrue($this->pool->hasItem('k'));
    }

    public function testNoExpiryStoresWithoutTtl(): void
    {
        self::assertTrue($this->pool->save($this->pool->getItem('k')->set('v')));

        self::assertArrayHasKey('k', $this->store->ttls);
        self::assertNull($this->store->ttls['k']);
    }

    public function testExpiresAfterSecondsBecomesTheTtl(): void
    {
        $this->pool->save($this->pool->getItem('k')->set('v')->expiresAfter(300));

        self::assertContains($this->store->ttls['k'], [299, 300]);
    }

    public function testExpiresAfterIntervalBecomesTheTtl(): void
    {
        $this->pool->save($this->pool->getItem('k')->set('v')->expiresAfter(new DateInterval('PT2M')));

        self::assertContains($this->store->ttls['k'], [119, 120]);
    }

    public function testExpiresAtBecomesTheTtl(): void
    {
        $this->pool->save($this->pool->getItem('k')->set('v')->expiresAt(new DateTimeImmutable('+1 hour')));

        self::assertContains($this->store->ttls['k'], [3599, 3600]);
    }

    public function testExpiryCanBeClearedAgain(): void
    {
        $this->pool->save($this->pool->getItem('k')->set('v')->expiresAfter(60)->expiresAt(null));

        self::assertNull($this->store->ttls['k']);
    }

    public function testPastOrZeroExpiryDeletesTheKey(): void
    {
        $this->pool->save($this->pool->getItem('a')->set('old'));
        $this->pool->save($this->pool->getItem('b')->set('old'));

        self::assertTrue($this->pool->save($this->pool->getItem('a')->set('new')->expiresAfter(0)));
        $past = new DateTimeImmutable('-1 minute');
        self::assertTrue($this->pool->save($this->pool->getItem('b')->set('new')->expiresAt($past)));

        self::assertSame([], $this->store->values);
    }

    public function testShortPortableKeysAreStoredUnchanged(): void
    {
        $key = 'keycloak.realm_list.' . sha1('x');

        self::assertSame($key, SimpleCachePool::storeKey($key));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function keysToHash(): iterable
    {
        yield 'longer than 64' => ['keycloak_bridge.catch_up.' . hash('sha256', 'demo')];
        yield 'reserved colon' => ['token:demo'];
        yield 'reserved slash' => ['http://kc/realms'];
        yield 'reserved braces' => ['{a}'];
        yield 'own prefix' => ['kc.abc'];
        yield 'empty' => [''];
    }

    #[DataProvider('keysToHash')]
    public function testOtherKeysAreHashedAndStillWork(string $key): void
    {
        $stored = SimpleCachePool::storeKey($key);
        self::assertMatchesRegularExpression('/^kc\.[0-9a-f]{32}$/D', $stored);

        $this->pool->save($this->pool->getItem($key)->set('v'));

        self::assertSame(['v'], array_values($this->store->values));
        self::assertSame('v', $this->pool->getItem($key)->get());
        self::assertSame($key, $this->pool->getItem($key)->getKey());
    }

    public function testDifferentKeysGetDifferentHashes(): void
    {
        self::assertNotSame(SimpleCachePool::storeKey('a:1'), SimpleCachePool::storeKey('a:2'));
    }

    public function testDeleteItemAndItems(): void
    {
        $long = str_repeat('x', 80);
        foreach (['a', 'b', $long] as $key) {
            $this->pool->save($this->pool->getItem($key)->set($key));
        }

        self::assertTrue($this->pool->deleteItem('a'));
        self::assertTrue($this->pool->deleteItems(['b', $long]));

        self::assertSame([], $this->store->values);
    }

    public function testGetItemsIsKeyedByPoolKey(): void
    {
        $this->pool->save($this->pool->getItem('a')->set(1));

        $items = $this->pool->getItems(['a', 'b']);

        self::assertSame(['a', 'b'], array_keys([...$items]));
        self::assertTrue($items['a']->isHit());
        self::assertFalse($items['b']->isHit());
    }

    public function testDeferredSaveIsWrittenAtOnce(): void
    {
        self::assertTrue($this->pool->saveDeferred($this->pool->getItem('k')->set('v')));
        self::assertSame('v', $this->store->values['k']);
        self::assertTrue($this->pool->commit());
    }

    public function testClearIsRefusedSoTheAppsCacheIsKept(): void
    {
        $this->store->values['app.session'] = 'kept';

        self::assertFalse($this->pool->clear());
        self::assertSame(['app.session' => 'kept'], $this->store->values);
    }

    public function testForeignItemIsNotSaved(): void
    {
        self::assertFalse($this->pool->save(new InMemoryCacheItem('k')->set('v')));
        self::assertSame([], $this->store->values);
    }

    public function testFailingStoreIsAMissAndAFailedWriteNotAnError(): void
    {
        $down = self::createStub(CacheInterface::class);
        foreach (['get', 'set', 'delete', 'deleteMultiple'] as $method) {
            $down->method($method)->willThrowException(new RuntimeException('redis://user:secret@redis down'));
        }
        $logger = new CollectingLogger();
        $pool = new SimpleCachePool($down, $logger);

        $item = $pool->getItem('k');
        self::assertFalse($item->isHit());
        self::assertFalse($pool->save($item->set('v')));
        self::assertFalse($pool->save($pool->getItem('k')->set('v')->expiresAfter(60)));
        self::assertFalse($pool->save($pool->getItem('k')->set('v')->expiresAfter(0)));
        self::assertFalse($pool->deleteItem('k'));
        self::assertFalse($pool->deleteItems(['k']));

        $warnings = $logger->recordsAt('warning');
        self::assertSame(
            ['read', 'write', 'read', 'write', 'read', 'delete', 'delete', 'delete'],
            array_map(static fn(array $record): mixed => $record['context']['operation'] ?? null, $warnings),
        );
        self::assertSame(RuntimeException::class, $warnings[0]['context']['class'] ?? null);
        self::assertStringNotContainsString('secret', json_encode($warnings, JSON_THROW_ON_ERROR));
    }

    public function testFailingStoreWithoutLoggerStillDegrades(): void
    {
        $down = self::createStub(CacheInterface::class);
        $down->method('get')->willThrowException(new RuntimeException('down'));

        self::assertFalse(new SimpleCachePool($down)->getItem('k')->isHit());
    }
}
