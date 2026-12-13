<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Tests\DTO\Realm\UserProfile;

use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\AttributeSelectorDto;
use Assert\InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class AttributeSelectorDtoTest extends TestCase
{
    public function testScopesRoundTrip(): void
    {
        $dto = AttributeSelectorDto::fromArray(['scopes' => ['profile', 'offline_access']]);

        self::assertSame(['profile', 'offline_access'], $dto->getScopes());
        self::assertFalse($dto->isAlways());
        self::assertSame(['scopes' => ['profile', 'offline_access']], $dto->toArray());
    }

    public function testASelectorWithoutScopesMeansAlwaysEnabled(): void
    {
        $dto = new AttributeSelectorDto();

        self::assertTrue($dto->isAlways());
        self::assertSame([], $dto->getScopes());
        self::assertSame([], $dto->toArray());
    }

    public function testUnknownFieldsArePreserved(): void
    {
        $dto = AttributeSelectorDto::fromArray(['scopes' => ['profile'], 'futureField' => ['a' => 1]]);

        self::assertSame(['futureField' => ['a' => 1]], $dto->getExtra());
        self::assertSame(['futureField' => ['a' => 1], 'scopes' => ['profile']], $dto->toArray());
    }

    public function testUnknownFieldsOfTheServerCopyAreMergedIn(): void
    {
        $current = AttributeSelectorDto::fromArray(['scopes' => ['email'], 'futureField' => 'kept']);
        $updated = new AttributeSelectorDto(scopes: ['profile']);

        $merged = $updated->withPreservedUnknownFieldsFrom($current);

        self::assertSame(['profile'], $merged->getScopes());
        self::assertSame(['futureField' => 'kept'], $merged->getExtra());
    }

    public function testBlankScopeIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new AttributeSelectorDto(scopes: ['profile', '']);
    }
}
