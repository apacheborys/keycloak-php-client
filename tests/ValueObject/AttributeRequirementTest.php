<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Tests\ValueObject;

use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\AttributeRequiredDto;
use Apacheborys\KeycloakPhpClient\ValueObject\AttributeRequirement;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class AttributeRequirementTest extends TestCase
{
    public function testOptionalHasNoRule(): void
    {
        self::assertNull(AttributeRequirement::optional()->getRule());
    }

    public function testRequiredKeepsTheRule(): void
    {
        $rule = new AttributeRequiredDto(roles: ['admin'], scopes: ['profile']);

        self::assertSame($rule, AttributeRequirement::required($rule)->getRule());
    }

    public function testRequiredAlwaysKeepsTheEmptyRule(): void
    {
        $rule = AttributeRequirement::required(new AttributeRequiredDto())->getRule();

        self::assertNotNull($rule);
        self::assertTrue($rule->isAlways());
    }

    public function testOnlyTheNamedConstructorsCreateARequirement(): void
    {
        self::assertFalse((new ReflectionClass(AttributeRequirement::class))->getConstructor()?->isPublic());
    }
}
