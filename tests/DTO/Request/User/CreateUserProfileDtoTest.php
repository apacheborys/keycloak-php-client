<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Tests\DTO\Request\User;

use Apacheborys\KeycloakPhpClient\DTO\Request\User\AttributeValueDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\CreateUserProfileDto;
use Assert\InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class CreateUserProfileDtoTest extends TestCase
{
    public function testToArray(): void
    {
        $dto = new CreateUserProfileDto(
            username: 'user@example.com',
            email: 'user@example.com',
            emailVerified: true,
            enabled: true,
            firstName: 'User',
            lastName: 'Example',
            realm: 'master',
            attributes: [
                new AttributeValueDto(
                    attributeName: 'external-user-id',
                    attributeValue: 'external-id-1',
                ),
                new AttributeValueDto(
                    attributeName: 'locale',
                    attributeValue: ['en', 'de'],
                ),
            ],
        );

        self::assertSame(
            [
                'username' => 'user@example.com',
                'email' => 'user@example.com',
                'emailVerified' => true,
                'enabled' => true,
                'firstName' => 'User',
                'lastName' => 'Example',
                'attributes' => [
                    'external-user-id' => ['external-id-1'],
                    'locale' => ['en', 'de'],
                ],
            ],
            $dto->toArray(),
        );
        self::assertSame('master', $dto->getRealm());
        self::assertSame('user@example.com', $dto->getEmail());
        self::assertCount(2, $dto->getAttributeDtos());
        self::assertSame(
            [
                'external-user-id' => ['external-id-1'],
                'locale' => ['en', 'de'],
            ],
            $dto->getAttributes(),
        );
    }

    public function testAttributesMapInputRemainsSupported(): void
    {
        $dto = new CreateUserProfileDto(
            username: 'user@example.com',
            email: 'user@example.com',
            emailVerified: true,
            enabled: true,
            firstName: 'User',
            lastName: 'Example',
            realm: 'master',
            attributes: [
                'external-user-id' => 42,
                'locale' => ['en', 'de'],
            ],
        );

        self::assertSame(
            [
                'external-user-id' => ['42'],
                'locale' => ['en', 'de'],
            ],
            $dto->getAttributes(),
        );
    }

    public function testInvalidEmailThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new CreateUserProfileDto(
            username: 'user@example.com',
            email: 'invalid-email',
            emailVerified: true,
            enabled: true,
            firstName: 'User',
            lastName: 'Example',
            realm: 'master',
        );
    }

    public function testInvalidAttributeValueThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new CreateUserProfileDto(
            username: 'user@example.com',
            email: 'user@example.com',
            emailVerified: true,
            enabled: true,
            firstName: 'User',
            lastName: 'Example',
            realm: 'master',
            // @phpstan-ignore argument.type (an untyped caller passes an integer)
            attributes: [
                'external-user-id' => [123],
            ],
        );
    }
}
