<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Tests\Event;

use Apacheborys\KeycloakPhpClient\Event\EnvelopeParser;
use Apacheborys\KeycloakPhpClient\Event\EventOriginKind;
use Apacheborys\KeycloakPhpClient\Event\MalformedEnvelopeException;
use Apacheborys\KeycloakPhpClient\Event\UnknownKeycloakEvent;
use Apacheborys\KeycloakPhpClient\Event\UnsupportedEnvelopeVersionException;
use Apacheborys\KeycloakPhpClient\Event\UserCreated;
use Apacheborys\KeycloakPhpClient\Event\UserDeleted;
use Apacheborys\KeycloakPhpClient\Event\UserEmailChanged;
use Apacheborys\KeycloakPhpClient\Event\UserEmailVerified;
use Apacheborys\KeycloakPhpClient\Event\UserGroupsChanged;
use Apacheborys\KeycloakPhpClient\Event\UserLocked;
use Apacheborys\KeycloakPhpClient\Event\UserPasswordChanged;
use Apacheborys\KeycloakPhpClient\Event\UserRolesChanged;
use Apacheborys\KeycloakPhpClient\Event\UserUpdated;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EnvelopeParserTest extends TestCase
{
    /**
     * @param array<string, mixed> $override
     *
     * @return array<string, mixed>
     */
    private static function envelope(array $override = []): array
    {
        return array_merge([
            'specversion' => '1',
            'id' => '3b0c6f1e-8a4d-4c1e-9f2a-1d2e3f4a5b6c',
            'type' => 'user.updated',
            'source' => 'keycloak',
            'realm' => 'demo',
            'occurredAt' => '2026-12-26T10:00:00.123Z',
            'userId' => '8f1e2d3c-4b5a-6978-8a9b-0c1d2e3f4a5b',
            'changes' => ['email', 'firstName'],
            'origin' => ['kind' => 'user', 'keycloakType' => 'UPDATE_PROFILE'],
        ], $override);
    }

    /**
     * @param array<string, mixed> $envelope
     */
    private static function json(array $envelope): string
    {
        return json_encode($envelope, JSON_THROW_ON_ERROR);
    }

    public function testReadsTheDocumentedExample(): void
    {
        $event = new EnvelopeParser()->parse(self::json(self::envelope()));

        self::assertInstanceOf(UserUpdated::class, $event);
        self::assertSame('user.updated', $event->getType());
        self::assertSame('3b0c6f1e-8a4d-4c1e-9f2a-1d2e3f4a5b6c', $event->getId());
        self::assertSame('demo', $event->getRealm());
        self::assertSame('2026-12-26T10:00:00.123000+00:00', $event->getOccurredAt()->format('Y-m-d\TH:i:s.uP'));
        self::assertSame('8f1e2d3c-4b5a-6978-8a9b-0c1d2e3f4a5b', $event->getUserId());
        self::assertSame(['email', 'firstName'], $event->getChanges());
        self::assertSame(EventOriginKind::User, $event->getOrigin()->getKind());
        self::assertSame('UPDATE_PROFILE', $event->getOrigin()->getKeycloakType());
    }

    /**
     * @return iterable<string, array{string, class-string}>
     */
    public static function types(): iterable
    {
        yield 'user.created' => ['user.created', UserCreated::class];
        yield 'user.updated' => ['user.updated', UserUpdated::class];
        yield 'user.email_changed' => ['user.email_changed', UserEmailChanged::class];
        yield 'user.email_verified' => ['user.email_verified', UserEmailVerified::class];
        yield 'user.password_changed' => ['user.password_changed', UserPasswordChanged::class];
        yield 'user.deleted' => ['user.deleted', UserDeleted::class];
        yield 'user.roles_changed' => ['user.roles_changed', UserRolesChanged::class];
        yield 'user.groups_changed' => ['user.groups_changed', UserGroupsChanged::class];
        yield 'user.locked' => ['user.locked', UserLocked::class];
    }

    /**
     * @param class-string $class
     */
    #[DataProvider('types')]
    public function testGivesOneClassPerType(string $type, string $class): void
    {
        $event = new EnvelopeParser()->fromArray(
            self::envelope(['type' => $type, 'origin' => ['kind' => 'admin', 'keycloakType' => 'CREATE:USER']]),
        );

        self::assertInstanceOf($class, $event);
        self::assertSame($type, $event->getType());
        self::assertSame('demo', $event->getRealm());
        self::assertSame('3b0c6f1e-8a4d-4c1e-9f2a-1d2e3f4a5b6c', $event->getId());
        self::assertSame('8f1e2d3c-4b5a-6978-8a9b-0c1d2e3f4a5b', $event->getUserId());
        self::assertSame(EventOriginKind::Admin, $event->getOrigin()->getKind());
        self::assertSame('CREATE:USER', $event->getOrigin()->getKeycloakType());
        self::assertSame(1_798_279_200_123, (int) $event->getOccurredAt()->format('Uv'));
    }

    public function testAnUnknownTypeIsKeptNotRefused(): void
    {
        $event = new EnvelopeParser()->fromArray(self::envelope(['type' => 'user.something_new', 'extra' => 1]));

        self::assertInstanceOf(UnknownKeycloakEvent::class, $event);
        self::assertSame('user.something_new', $event->getType());
        self::assertSame('demo', $event->getRealm());
        self::assertSame('3b0c6f1e-8a4d-4c1e-9f2a-1d2e3f4a5b6c', $event->getId());
        self::assertSame('8f1e2d3c-4b5a-6978-8a9b-0c1d2e3f4a5b', $event->getUserId());
        self::assertSame('UPDATE_PROFILE', $event->getOrigin()->getKeycloakType());
    }

    public function testUserIdAndChangesAreOptional(): void
    {
        $envelope = self::envelope();
        unset($envelope['userId'], $envelope['changes']);

        $event = new EnvelopeParser()->fromArray($envelope);

        self::assertInstanceOf(UserUpdated::class, $event);
        self::assertNull($event->getUserId());
        self::assertSame([], $event->getChanges());
    }

    public function testReadsATimeWithoutFractionAndWithMicroseconds(): void
    {
        $parser = new EnvelopeParser();

        self::assertSame(
            '2026-12-26T10:00:00.000000',
            $parser->fromArray(self::envelope(['occurredAt' => '2026-12-26T10:00:00Z']))
                ->getOccurredAt()->format('Y-m-d\TH:i:s.u'),
        );
        self::assertSame(
            '2026-12-26T10:00:00.123456',
            $parser->fromArray(self::envelope(['occurredAt' => '2026-12-26T10:00:00.123456Z']))
                ->getOccurredAt()->format('Y-m-d\TH:i:s.u'),
        );
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function unsupportedVersions(): iterable
    {
        yield 'two' => ['2'];
        yield 'number one' => [1];
        yield 'null' => [null];
        yield 'list' => [['1']];
    }

    #[DataProvider('unsupportedVersions')]
    public function testRefusesOtherSpecVersions(mixed $version): void
    {
        $this->expectException(UnsupportedEnvelopeVersionException::class);
        new EnvelopeParser()->fromArray(self::envelope(['specversion' => $version]));
    }

    public function testNamesTheUnsupportedVersion(): void
    {
        try {
            new EnvelopeParser()->fromArray(self::envelope(['specversion' => '2']));
            self::fail('expected a refusal');
        } catch (UnsupportedEnvelopeVersionException $exception) {
            self::assertSame('2', $exception->getSpecVersion());
            self::assertSame('Unsupported envelope specversion: 2', $exception->getMessage());
        }
    }

    public function testCutsALongUnsupportedVersionInTheMessage(): void
    {
        $this->expectExceptionMessageIsOrContains('Unsupported envelope specversion: ' . str_repeat('9', 16));
        new EnvelopeParser()->fromArray(self::envelope(['specversion' => str_repeat('9', 40)]));
    }

    public function testNamesTheTypeOfANonScalarVersion(): void
    {
        $this->expectExceptionMessageIsOrContains('Unsupported envelope specversion: array');
        new EnvelopeParser()->fromArray(self::envelope(['specversion' => ['1']]));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function malformed(): iterable
    {
        $without = static function (string $field): array {
            $envelope = self::envelope();
            unset($envelope[$field]);

            return $envelope;
        };

        yield 'no specversion' => [$without('specversion'), 'no specversion'];
        yield 'no source' => [$without('source'), 'source is not keycloak'];
        yield 'another source' => [self::envelope(['source' => 'other']), 'source is not keycloak'];
        yield 'no id' => [$without('id'), '"id"'];
        yield 'empty id' => [self::envelope(['id' => '']), '"id"'];
        yield 'numeric id' => [self::envelope(['id' => 5]), '"id"'];
        yield 'no type' => [$without('type'), '"type"'];
        yield 'empty realm' => [self::envelope(['realm' => '']), '"realm"'];
        yield 'no time' => [$without('occurredAt'), '"occurredAt"'];
        yield 'time without zone' => [self::envelope(['occurredAt' => '2026-12-26T10:00:00.123']), 'UTC date-time'];
        yield 'time with an offset' => [self::envelope(['occurredAt' => '2026-12-26T10:00:00+01:00']), 'UTC date-time'];
        yield 'time with a newline' => [self::envelope(['occurredAt' => "2026-12-26T10:00:00Z\n"]), 'UTC date-time'];
        yield 'time with a prefix' => [self::envelope(['occurredAt' => 'x2026-12-26T10:00:00Z']), 'UTC date-time'];
        yield 'impossible date' => [self::envelope(['occurredAt' => '2026-02-30T10:00:00Z']), 'not a valid date'];
        yield 'impossible hour' => [self::envelope(['occurredAt' => '2026-12-26T25:00:00.001Z']), 'not a valid date'];
        yield 'empty user id' => [self::envelope(['userId' => '']), '"userId"'];
        yield 'null user id' => [self::envelope(['userId' => null]), '"userId"'];
        yield 'no origin' => [$without('origin'), '"origin"'];
        yield 'origin not an object' => [self::envelope(['origin' => 'user']), '"origin"'];
        yield 'unknown origin kind' => [self::envelope(['origin' => ['kind' => 'sys', 'keycloakType' => 'X']]), 'kind'];
        yield 'origin kind a number' => [self::envelope(['origin' => ['kind' => 1, 'keycloakType' => 'X']]), 'kind'];
        yield 'no keycloak type' => [self::envelope(['origin' => ['kind' => 'user']]), 'origin.keycloakType'];
        yield 'empty keycloak type' => [
            self::envelope(['origin' => ['kind' => 'user', 'keycloakType' => '']]),
            'origin.keycloakType',
        ];
        yield 'changes not a list' => [self::envelope(['changes' => ['a' => 'email']]), '"changes"'];
        yield 'changes a string' => [self::envelope(['changes' => 'email']), '"changes"'];
        yield 'changes with a number' => [self::envelope(['changes' => ['email', 3]]), '"changes"'];
        yield 'changes with an empty name' => [self::envelope(['changes' => ['']]), '"changes"'];
    }

    /**
     * @param array<string, mixed> $envelope
     */
    #[DataProvider('malformed')]
    public function testRefusesBrokenEnvelopes(array $envelope, string $message): void
    {
        $this->expectException(MalformedEnvelopeException::class);
        $this->expectExceptionMessageIsOrContains($message);
        new EnvelopeParser()->parse(self::json($envelope));
    }

    public function testChangesAreCheckedOnlyForUserUpdated(): void
    {
        $event = new EnvelopeParser()->fromArray(self::envelope(['type' => 'user.created', 'changes' => 'ignored']));

        self::assertInstanceOf(UserCreated::class, $event);
    }

    public function testRefusesBodiesThatAreNotJsonObjects(): void
    {
        foreach (['', 'not json', '"text"', '12', 'null'] as $body) {
            try {
                new EnvelopeParser()->parse($body);
                self::fail('expected a refusal of ' . $body);
            } catch (MalformedEnvelopeException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testRefusesBodiesOver64KiB(): void
    {
        $body = self::json(self::envelope(['pad' => str_repeat('x', 65_536)]));

        $this->expectException(MalformedEnvelopeException::class);
        $this->expectExceptionMessageIsOrContains('larger than 64 KiB');
        new EnvelopeParser()->parse($body);
    }

    public function testReadsABodyOfExactly64KiB(): void
    {
        $body = self::json(self::envelope(['pad' => '']));
        $body = self::json(self::envelope(['pad' => str_repeat('x', 65_536 - strlen($body))]));
        self::assertSame(65_536, strlen($body));

        self::assertInstanceOf(UserUpdated::class, new EnvelopeParser()->parse($body));
    }

    public function testRefusesDeeplyNestedJson(): void
    {
        $this->expectException(MalformedEnvelopeException::class);
        $this->expectExceptionMessageIsOrContains('not valid JSON');
        new EnvelopeParser()->parse(self::json(self::envelope(['deep' => [[[[[[[[1]]]]]]]]])));
    }

    public function testReadsTheDeepestAllowedNesting(): void
    {
        $event = new EnvelopeParser()->parse(self::json(self::envelope(['deep' => [[[[[[1]]]]]]])));

        self::assertInstanceOf(UserUpdated::class, $event);
    }
}
