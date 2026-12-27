<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Tests\Event;

use Apacheborys\KeycloakPhpClient\DTO\Request\Event\GetStoredEventsDto;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class GetStoredEventsDtoTest extends TestCase
{
    public function testBuildsTheQueryAndTheNextPage(): void
    {
        $dto = new GetStoredEventsDto('demo', 1_000, 0, 50, ['A B', 'C']);

        self::assertSame('demo', $dto->getRealm());
        self::assertSame(1_000, $dto->getDateFromMs());
        self::assertSame('direction=asc&dateFrom=1000&first=0&max=50&type=A%20B&type=C', $dto->getQuery('type'));
        self::assertSame('direction=asc&dateFrom=1000&first=50&max=50&t=A%20B&t=C', $dto->nextPage()->getQuery('t'));
        self::assertSame('direction=asc&dateFrom=0&first=0&max=100', new GetStoredEventsDto('r', 0)->getQuery('type'));
    }

    public function testRefusesImpossiblePages(): void
    {
        new GetStoredEventsDto('r', 0, 0, 1);
        foreach ([['', 0, 0, 1], ['r', -1, 0, 1], ['r', 0, -1, 1], ['r', 0, 0, 0]] as [$realm, $from, $first, $max]) {
            try {
                new GetStoredEventsDto($realm, $from, $first, $max);
                self::fail('expected a refusal');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
