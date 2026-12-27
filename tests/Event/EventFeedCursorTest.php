<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Tests\Event;

use Apacheborys\KeycloakPhpClient\Event\EventFeedCursor;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EventFeedCursorTest extends TestCase
{
    public function testSurvivesStorage(): void
    {
        $cursor = new EventFeedCursor(1_798_279_200_123, ['a' => 1_798_279_200_000, 'b' => 1_798_279_200_123]);

        $stored = json_decode(json_encode($cursor->toArray(), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($stored);

        self::assertEquals($cursor, EventFeedCursor::fromArray($stored));
        self::assertSame(
            ['time' => 1_798_279_200_123, 'seen' => ['a' => 1_798_279_200_000, 'b' => 1_798_279_200_123]],
            $cursor->toArray(),
        );
    }

    public function testStartsAtTheEpochOrAtAGivenTime(): void
    {
        self::assertSame(0, EventFeedCursor::fromTheStart()->getTimeMs());
        self::assertSame([], EventFeedCursor::fromTheStart()->getSeen());
        $since = EventFeedCursor::since(new DateTimeImmutable('2026-12-26T10:00:00.123456Z'));
        self::assertSame(1_798_279_200_123, $since->getTimeMs());
        self::assertSame(0, EventFeedCursor::since(new DateTimeImmutable('1969-12-31T23:59:59Z'))->getTimeMs());
    }

    public function testAMissingSeenListIsEmpty(): void
    {
        self::assertSame([], EventFeedCursor::fromArray(['time' => 5])->getSeen());
    }

    /**
     * @return iterable<string, array{array<mixed>}>
     */
    public static function broken(): iterable
    {
        yield 'empty' => [[]];
        yield 'time as text' => [['time' => '5']];
        yield 'negative time' => [['time' => -1]];
        yield 'seen not a map' => [['time' => 5, 'seen' => 'x']];
        yield 'seen with a numeric key' => [['time' => 5, 'seen' => [1 => 5]]];
        yield 'seen with a text time' => [['time' => 5, 'seen' => ['a' => '5']]];
    }

    /**
     * @param array<mixed> $data
     */
    #[DataProvider('broken')]
    public function testRefusesWhatIsNotACursor(array $data): void
    {
        $this->expectException(InvalidArgumentException::class);
        EventFeedCursor::fromArray($data);
    }
}
