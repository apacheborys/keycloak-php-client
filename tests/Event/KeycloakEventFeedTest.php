<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Tests\Event;

use Apacheborys\KeycloakPhpClient\DTO\Request\Event\GetStoredEventsDto;
use Apacheborys\KeycloakPhpClient\Event\EventFeedCursor;
use Apacheborys\KeycloakPhpClient\Event\EventFeedUnsupportedException;
use Apacheborys\KeycloakPhpClient\Event\KeycloakEvent;
use Apacheborys\KeycloakPhpClient\Event\KeycloakEventFeed;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakAuthorizationException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakErrorContext;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakTransportException;
use Apacheborys\KeycloakPhpClient\Http\EventStoreHttpClientInterface;
use Apacheborys\KeycloakPhpClient\Tests\Support\Event\InMemoryEventStore;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class KeycloakEventFeedTest extends TestCase
{
    private const int T = 1_798_279_200_000;

    public function testReadsUserAndAdminEventsOldestFirstAndSkipsUnmappedOnes(): void
    {
        $store = new InMemoryEventStore();
        $store->addUser('u1', self::T + 30, 'REGISTER');
        $store->addAdmin('a1', self::T + 10);
        $store->addAdmin('a2', self::T + 20, 'CREATE', 'GROUP');
        $store->addUser('u2', self::T + 20, 'UPDATE_CREDENTIAL', ['details' => ['credential_type' => 'otp']]);

        $page = new KeycloakEventFeed($store)->read('demo', EventFeedCursor::fromTheStart());

        self::assertSame(['a1:user.created', 'u1:user.created'], self::ids($page->getEvents()));
        self::assertSame('demo', $page->getEvents()[0]->getRealm());
        self::assertFalse($page->hasMore());
        self::assertSame(self::T + 30, $page->getCursor()->getTimeMs());
        self::assertSame(
            ['a1' => self::T + 10, 'u2' => self::T + 20, 'u1' => self::T + 30],
            $page->getCursor()->getSeen(),
        );
    }

    public function testOrdersEventsOfTheSameMillisecondById(): void
    {
        $store = new InMemoryEventStore();
        $store->addUser('b', self::T);
        $store->addAdmin('c', self::T);
        $store->addAdmin('a', self::T);

        $page = new KeycloakEventFeed($store)->read('demo', EventFeedCursor::fromTheStart());

        self::assertSame(['a:user.created', 'b:user.created', 'c:user.created'], self::ids($page->getEvents()));
    }

    public function testQueriesFromTheOverlapBeforeTheCursorWithTheMappedTypes(): void
    {
        $store = new InMemoryEventStore();

        new KeycloakEventFeed($store, 60_000, 50)->read('demo', new EventFeedCursor(self::T));

        self::assertSame(
            [
                'user direction=asc&dateFrom=' . (self::T - 60_000) . '&first=0&max=50'
                    . '&type=REGISTER&type=UPDATE_PROFILE'
                    . '&type=UPDATE_EMAIL&type=VERIFY_EMAIL&type=UPDATE_PASSWORD&type=UPDATE_CREDENTIAL'
                    . '&type=DELETE_ACCOUNT&type=USER_DISABLED_BY_TEMPORARY_LOCKOUT'
                    . '&type=USER_DISABLED_BY_PERMANENT_LOCKOUT',
                'admin direction=asc&dateFrom=' . (self::T - 60_000) . '&first=0&max=50&resourceTypes=USER'
                    . '&resourceTypes=REALM_ROLE_MAPPING&resourceTypes=CLIENT_ROLE_MAPPING'
                    . '&resourceTypes=GROUP_MEMBERSHIP',
            ],
            $store->queries,
        );
    }

    public function testNeverQueriesBeforeTheEpoch(): void
    {
        $store = new InMemoryEventStore();

        new KeycloakEventFeed($store)->read('demo', new EventFeedCursor(10));

        self::assertStringContainsString('dateFrom=0&', $store->queries[0]);
    }

    public function testAnEmptyReadKeepsTheCursor(): void
    {
        $cursor = new EventFeedCursor(self::T, ['x' => self::T - 5]);

        $page = new KeycloakEventFeed(new InMemoryEventStore())->read('demo', $cursor);

        self::assertSame([], $page->getEvents());
        self::assertEquals($cursor, $page->getCursor());
        self::assertFalse($page->hasMore());
    }

    public function testGivesALateCommitInsideTheOverlapOnceAndNothingTwice(): void
    {
        $store = new InMemoryEventStore();
        $feed = new KeycloakEventFeed($store);
        $store->addUser('e1', self::T);
        $store->addUser('e2', self::T + 1_000);
        $first = $feed->read('demo', EventFeedCursor::fromTheStart());
        self::assertSame(['e1:user.created', 'e2:user.created'], self::ids($first->getEvents()));

        // Committed after e2 was read, with an earlier time, inside the overlap.
        $store->addUser('late', self::T + 500);
        $store->addUser('e3', self::T + 2_000);
        $second = $feed->read('demo', $first->getCursor());
        self::assertSame(['late:user.created', 'e3:user.created'], self::ids($second->getEvents()));

        $third = $feed->read('demo', $second->getCursor());
        self::assertSame([], $third->getEvents());
    }

    public function testMissesACommitLaterThanTheOverlap(): void
    {
        $store = new InMemoryEventStore();
        $feed = new KeycloakEventFeed($store, 1_000);
        $store->addUser('e1', self::T + 5_000);
        $cursor = $feed->read('demo', EventFeedCursor::fromTheStart())->getCursor();

        $store->addUser('too-late', self::T + 3_999);
        $store->addUser('in-time', self::T + 4_000);

        self::assertSame(['in-time:user.created'], self::ids($feed->read('demo', $cursor)->getEvents()));
    }

    public function testKeepsOnlyTheIdsInsideTheOverlap(): void
    {
        $store = new InMemoryEventStore();
        $store->addUser('old', self::T);
        $store->addUser('edge', self::T + 9_000);
        $store->addUser('new', self::T + 10_000);

        $cursor = new EventFeedCursor(self::T, ['gone' => self::T - 1]);
        $page = new KeycloakEventFeed($store, 1_000)->read('demo', $cursor);

        self::assertSame(['edge' => self::T + 9_000, 'new' => self::T + 10_000], $page->getCursor()->getSeen());
    }

    public function testReadsInPagesUpToTheLimitAndThenSaysThereIsMore(): void
    {
        $store = new InMemoryEventStore();
        for ($i = 0; $i < 25; ++$i) {
            $store->addUser(sprintf('u%02d', $i), self::T + $i * 10);
        }

        $feed = new KeycloakEventFeed($store, 0, 4);
        $all = [];
        $cursor = EventFeedCursor::fromTheStart();
        $reads = 0;
        do {
            $page = $feed->read('demo', $cursor, 10);
            $all = array_merge($all, self::ids($page->getEvents()));
            $cursor = $page->getCursor();
            ++$reads;
        } while ($page->hasMore() && $reads < 10);

        self::assertSame(3, $reads);
        self::assertCount(25, $all);
        self::assertSame($all, array_values(array_unique($all)));
        self::assertSame('u00:user.created', $all[0]);
        self::assertSame('u24:user.created', $all[24]);
    }

    public function testAStreamCutAtItsLimitHoldsBackLaterEventsOfTheOtherKind(): void
    {
        $store = new InMemoryEventStore();
        for ($i = 0; $i < 6; ++$i) {
            $store->addUser('u' . $i, self::T + $i * 10);
        }

        $store->addAdmin('a-late', self::T + 1_000);
        $store->addAdmin('a-early', self::T + 15);
        $feed = new KeycloakEventFeed($store, 60_000, 2);

        $first = $feed->read('demo', EventFeedCursor::fromTheStart(), 2);
        self::assertTrue($first->hasMore());
        // The user stream stopped at T+10, so a-early (T+15) waits although the admin stream read it.
        self::assertSame(['u0:user.created', 'u1:user.created'], self::ids($first->getEvents()));
        self::assertSame(self::T + 10, $first->getCursor()->getTimeMs());

        $rest = [];
        $cursor = $first->getCursor();
        for ($i = 0; $i < 5; ++$i) {
            $page = $feed->read('demo', $cursor, 2);
            $rest = array_merge($rest, self::ids($page->getEvents()));
            $cursor = $page->getCursor();
        }

        self::assertSame(
            [
                'a-early:user.created', 'u2:user.created', 'u3:user.created',
                'u4:user.created', 'u5:user.created', 'a-late:user.created',
            ],
            $rest,
        );
    }

    public function testDoesNotStallWhenTheOverlapHoldsMoreThanTheLimit(): void
    {
        $store = new InMemoryEventStore();
        for ($i = 0; $i < 30; ++$i) {
            $store->addUser('u' . $i, self::T + $i);
        }

        $feed = new KeycloakEventFeed($store, 60_000, 5);
        $cursor = $feed->read('demo', EventFeedCursor::fromTheStart(), 30)->getCursor();
        $store->addUser('next', self::T + 100);

        $page = $feed->read('demo', $cursor, 1);

        self::assertSame(['next:user.created'], self::ids($page->getEvents()));
    }

    public function testGivesAnEventOnceEvenIfAShiftedPageReturnsItAgain(): void
    {
        $store = new class implements EventStoreHttpClientInterface {
            public function getUserEvents(GetStoredEventsDto $dto): array
            {
                $e1 = ['id' => 'e1', 'time' => 10, 'type' => 'REGISTER'];
                $e2 = ['id' => 'e2', 'time' => 20, 'type' => 'REGISTER'];

                return str_contains($dto->getQuery('type'), 'first=0&') ? [$e1, $e2] : [$e2];
            }

            public function getAdminEvents(GetStoredEventsDto $dto): array
            {
                return [];
            }
        };

        $page = new KeycloakEventFeed($store, 0, 2)->read('demo', EventFeedCursor::fromTheStart());

        self::assertSame(['e1:user.created', 'e2:user.created'], self::ids($page->getEvents()));
    }

    public function testRefusesAStoreThatIgnoresThePageOffset(): void
    {
        $store = new readonly class implements EventStoreHttpClientInterface {
            public function getUserEvents(GetStoredEventsDto $dto): array
            {
                return [
                    ['id' => 'e1', 'time' => 10, 'type' => 'REGISTER'],
                    ['id' => 'e2', 'time' => 10, 'type' => 'REGISTER'],
                ];
            }

            public function getAdminEvents(GetStoredEventsDto $dto): array
            {
                return [];
            }
        };

        $this->expectException(EventFeedUnsupportedException::class);
        $this->expectExceptionMessageIsOrContains('ignores the page offset');
        new KeycloakEventFeed($store, 0, 2)->read('demo', EventFeedCursor::fromTheStart());
    }

    public function testRefusesAKeycloakThatRejectsMillisecondDates(): void
    {
        $store = $this->failingStore(new KeycloakTransportException(new KeycloakErrorContext('GET', '/x', 400)));

        try {
            new KeycloakEventFeed($store)->read('demo', EventFeedCursor::fromTheStart());
            self::fail('expected the feed to be refused');
        } catch (EventFeedUnsupportedException $exception) {
            self::assertStringContainsString('refused the query with 400', $exception->getMessage());
            self::assertStringContainsString('Use the full reconcile instead', $exception->getMessage());
            self::assertInstanceOf(KeycloakTransportException::class, $exception->getPrevious());
        }
    }

    public function testPassesOtherErrorsOn(): void
    {
        $denied = new KeycloakAuthorizationException(new KeycloakErrorContext('GET', '/x', 403));
        $this->expectExceptionObject($denied);
        new KeycloakEventFeed($this->failingStore($denied))->read('demo', EventFeedCursor::fromTheStart());
    }

    public function testPassesOtherTransportErrorsOn(): void
    {
        $error = new KeycloakTransportException(new KeycloakErrorContext('GET', '/x', 418));
        $this->expectExceptionObject($error);
        new KeycloakEventFeed($this->failingStore($error))->read('demo', EventFeedCursor::fromTheStart());
    }

    public function testRefusesEventsWithoutIds(): void
    {
        $store = new InMemoryEventStore();
        $store->userEvents[] = ['time' => self::T, 'type' => 'REGISTER'];

        $this->expectException(EventFeedUnsupportedException::class);
        $this->expectExceptionMessageIsOrContains('its events have no id');
        new KeycloakEventFeed($store)->read('demo', EventFeedCursor::fromTheStart());
    }

    public function testRefusesEventsNewestFirst(): void
    {
        $store = new class implements EventStoreHttpClientInterface {
            public function getUserEvents(GetStoredEventsDto $dto): array
            {
                return [
                    ['id' => 'b', 'time' => 20, 'type' => 'REGISTER'],
                    ['id' => 'a', 'time' => 10, 'type' => 'REGISTER'],
                ];
            }

            public function getAdminEvents(GetStoredEventsDto $dto): array
            {
                return [];
            }
        };

        $this->expectException(EventFeedUnsupportedException::class);
        $this->expectExceptionMessageIsOrContains('not oldest first');
        new KeycloakEventFeed($store)->read('demo', EventFeedCursor::fromTheStart());
    }

    public function testRefusesEventsOlderThanTheQuery(): void
    {
        $store = new InMemoryEventStore();
        $store->userEvents[] = ['id' => 'x', 'time' => self::T - 61_000, 'type' => 'REGISTER'];
        $feed = new KeycloakEventFeed(new readonly class ($store) implements EventStoreHttpClientInterface {
            public function __construct(private InMemoryEventStore $store) {}

            public function getUserEvents(GetStoredEventsDto $dto): array
            {
                return $this->store->userEvents;
            }

            public function getAdminEvents(GetStoredEventsDto $dto): array
            {
                return [];
            }
        });

        $this->expectException(EventFeedUnsupportedException::class);
        $feed->read('demo', new EventFeedCursor(self::T));
    }

    public function testRefusesEventsWithoutATime(): void
    {
        $store = new InMemoryEventStore();
        $store->userEvents[] = ['id' => 'x', 'time' => 0, 'type' => 'REGISTER'];
        $store->userEvents[] = ['id' => 'y', 'time' => '5', 'type' => 'REGISTER'];

        $this->expectException(EventFeedUnsupportedException::class);
        new KeycloakEventFeed($store)->read('demo', EventFeedCursor::fromTheStart());
    }

    public function testChecksItsSettings(): void
    {
        new KeycloakEventFeed(new InMemoryEventStore(), 0, 1)->read('demo', EventFeedCursor::fromTheStart(), 1);

        foreach ([[-1, 1, 1], [0, 0, 1], [0, 1, 0]] as [$overlap, $pageSize, $limit]) {
            try {
                new KeycloakEventFeed(new InMemoryEventStore(), $overlap, $pageSize)
                    ->read('demo', EventFeedCursor::fromTheStart(), $limit);
                self::fail(sprintf('expected a refusal of %d/%d/%d', $overlap, $pageSize, $limit));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testUsesTheDocumentedDefaults(): void
    {
        $store = new InMemoryEventStore();
        for ($i = 0; $i < 600; ++$i) {
            $store->addUser('u' . $i, self::T + $i);
        }

        $page = new KeycloakEventFeed($store)->read('demo', new EventFeedCursor(self::T + 60_000));

        self::assertStringContainsString('dateFrom=' . self::T . '&first=0&max=100&', $store->queries[0]);
        self::assertCount(500, $page->getEvents());
        self::assertTrue($page->hasMore());
    }

    private function failingStore(\Throwable $error): EventStoreHttpClientInterface
    {
        return new readonly class ($error) implements EventStoreHttpClientInterface {
            public function __construct(private \Throwable $error) {}

            public function getUserEvents(GetStoredEventsDto $dto): array
            {
                throw $this->error;
            }

            public function getAdminEvents(GetStoredEventsDto $dto): array
            {
                throw $this->error;
            }
        };
    }

    /**
     * @param list<KeycloakEvent> $events
     *
     * @return list<string>
     */
    private static function ids(array $events): array
    {
        return array_map(static fn(KeycloakEvent $e): string => $e->getId() . ':' . $e->getType(), $events);
    }
}
