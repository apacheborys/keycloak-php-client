<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Tests\Event;

use Apacheborys\KeycloakPhpClient\Event\EnvelopeParser;
use Apacheborys\KeycloakPhpClient\Event\StoredEventMapper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

final class StoredEventMapperTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, array<mixed>, array<string, mixed>|null}>
     */
    public static function sharedVectors(): iterable
    {
        foreach (self::vectors() as $vector) {
            yield $vector['name'] => [$vector['kind'], $vector['realm'], $vector['event'], $vector['envelope']];
        }
    }

    /**
     * @return list<array{
     *     name: string, kind: string, realm: string, event: array<mixed>, envelope: array<string, mixed>|null
     * }>
     */
    private static function vectors(): array
    {
        $file = json_decode(
            (string) file_get_contents(__DIR__ . '/../Fixtures/events/mapping-vectors.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        self::assertIsArray($file);
        self::assertIsArray($file['vectors']);
        self::assertGreaterThan(20, count($file['vectors']));

        $vectors = [];
        foreach ($file['vectors'] as $vector) {
            self::assertIsArray($vector);
            self::assertIsString($vector['name']);
            self::assertIsString($vector['kind']);
            self::assertIsString($vector['realm']);
            self::assertIsArray($vector['event']);
            $envelope = $vector['envelope'];
            if ($envelope !== null) {
                self::assertIsArray($envelope);
                $envelope = array_combine(array_map(strval(...), array_keys($envelope)), $envelope);
            }

            $vectors[] = [
                'name' => $vector['name'],
                'kind' => $vector['kind'],
                'realm' => $vector['realm'],
                'event' => $vector['event'],
                'envelope' => $envelope,
            ];
        }

        return $vectors;
    }

    /**
     * @param array<mixed> $event
     * @param array<string, mixed>|null $envelope
     */
    #[DataProvider('sharedVectors')]
    public function testGivesTheEnvelopeOfTheJavaListener(
        string $kind,
        string $realm,
        array $event,
        ?array $envelope,
    ): void {
        $mapper = new StoredEventMapper();
        $actual = $kind === 'user' ? $mapper->mapUserEvent($event, $realm) : $mapper->mapAdminEvent($event, $realm);

        self::assertSame($envelope, $actual);
        if ($actual !== null) {
            self::assertSame($envelope['type'] ?? null, new EnvelopeParser()->fromArray($actual)->getType());
        }
    }

    public function testNoPersonalDataLeavesTheMapper(): void
    {
        $mapper = new StoredEventMapper();
        $out = '';
        foreach (self::vectors() as $vector) {
            $envelope = $vector['kind'] === 'user'
                ? $mapper->mapUserEvent($vector['event'], 'demo')
                : $mapper->mapAdminEvent($vector['event'], 'demo');
            $out .= json_encode($envelope, JSON_THROW_ON_ERROR);
        }

        foreach (['203.0.113.7', 'ann', 'Ann', 'Lee', 'Smith', '@', '+1555', 'MOs5afJwkQaAjSQaVe5KZAed', 'account',
            'realmId', 'clientId', 'sessionId', 'ipAddress', 'details', 'authDetails', 'representation',
            '915fcc9f-8b60-4cf0-9e6b-f7f6a488e8f7', '3fe78ffc-b225-4be9-860e-596b39ca38b2',
            'username_in_use'] as $needle) {
            self::assertStringNotContainsString($needle, $out, $needle);
        }
    }

    public function testUsesTheRealmItIsGiven(): void
    {
        $envelope = new StoredEventMapper()->mapUserEvent(self::user('REGISTER'), 'other');

        self::assertSame('other', $envelope['realm'] ?? null);
    }

    public function testWritesTheTimeInUtcWithMilliseconds(): void
    {
        $mapper = new StoredEventMapper();

        $at = static fn(int $time): mixed
            => $mapper->mapUserEvent(self::user('REGISTER', time: $time), 'r')['occurredAt'] ?? null;

        self::assertSame('1970-01-01T00:00:00.000Z', $at(0));
        self::assertSame('2026-12-26T10:00:00.007Z', $at(1_798_279_200_007));
        self::assertSame('2026-12-26T10:00:00.999Z', $at(1_798_279_200_999));
    }

    public function testKeepsChangesUnderTheListenersBoundAndDropsThemOver(): void
    {
        $mapper = new StoredEventMapper();
        $small = $mapper->mapUserEvent(self::user('UPDATE_PROFILE', ['updated_' . str_repeat('a', 100) => 'x']), 'r');
        self::assertSame([str_repeat('a', 100)], $small['changes'] ?? null);

        $details = [];
        for ($i = 0; $i < 400; ++$i) {
            $details['updated_attribute_' . str_repeat('x', 30) . $i] = 'v';
        }

        $large = $mapper->mapUserEvent(self::user('UPDATE_PROFILE', $details), 'r');
        self::assertIsArray($large);
        self::assertArrayNotHasKey('changes', $large);
        self::assertSame('user.updated', $large['type']);
    }

    public function testTheBoundIsSixteenKibibytesOfUnescapedJson(): void
    {
        $mapper = new StoredEventMapper();
        $base = $mapper->mapUserEvent(self::user('UPDATE_PROFILE', ['updated_' => 'x']), 'r');
        self::assertIsArray($base);
        $size = strlen(json_encode($base + ['changes' => ['']], JSON_THROW_ON_ERROR));
        $fits = 16_384 - $size;
        $profile = static fn(string $name): ?array => $mapper->mapUserEvent(
            self::user('UPDATE_PROFILE', ['updated_' . $name => 'x']),
            'r',
        );

        // Slashes and non-ASCII letters count as written by the listener, unescaped.
        $exact = str_repeat('é/', intdiv($fits, 3)) . str_repeat('a', $fits % 3);
        self::assertSame($fits, strlen($exact));

        self::assertSame([$exact], $profile($exact)['changes'] ?? null);
        self::assertArrayNotHasKey('changes', $profile($exact . 'a') ?? []);
    }

    public function testSortsAndDeduplicatesChangedFieldNames(): void
    {
        $envelope = new StoredEventMapper()->mapUserEvent(
            self::user('UPDATE_PROFILE', ['updated_zeta' => '1', 'updated_email' => 'a', 'updated_first_name' => 'b',
                'updated_firstName' => 'c', 'updated_123' => 'd', 'updated' => 'e', 'previous_email' => 'f', 0 => 'g']),
            'r',
        );

        self::assertSame(['123', 'email', 'firstName', 'zeta'], $envelope['changes'] ?? null);
    }

    public function testIgnoresDetailsThatAreNotAnObject(): void
    {
        $envelope = new StoredEventMapper()->mapUserEvent(self::user('UPDATE_PROFILE', 'junk'), 'r');

        self::assertIsArray($envelope);
        self::assertArrayNotHasKey('changes', $envelope);
    }

    public function testLeavesOutAnEmptyOrMissingUserId(): void
    {
        $mapper = new StoredEventMapper();
        $event = self::user('REGISTER');
        $event['userId'] = '';
        self::assertArrayNotHasKey('userId', $mapper->mapUserEvent($event, 'r') ?? []);
        $event['userId'] = 7;
        self::assertArrayNotHasKey('userId', $mapper->mapUserEvent($event, 'r') ?? []);
    }

    /**
     * @return iterable<string, array{array<mixed>, string}>
     */
    public static function brokenUserEvents(): iterable
    {
        $event = self::user('REGISTER');
        yield 'no id' => [array_diff_key($event, ['id' => 0]), 'no id'];
        yield 'empty id' => [['id' => ''] + $event, 'no id'];
        yield 'no time' => [array_diff_key($event, ['time' => 0]), 'no time'];
        yield 'time as text' => [['time' => '1'] + $event, 'no time'];
        yield 'negative time' => [['time' => -1] + $event, 'no time'];
        yield 'no type' => [array_diff_key($event, ['type' => 0]), 'has no type'];
        yield 'empty type' => [['type' => ''] + $event, 'has no type'];
    }

    /**
     * @param array<mixed> $event
     */
    #[DataProvider('brokenUserEvents')]
    public function testRefusesBrokenUserEvents(array $event, string $message): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessageIsOrContains($message);
        new StoredEventMapper()->mapUserEvent($event, 'r');
    }

    public function testRefusesAdminEventsWithoutIdOrTime(): void
    {
        $mapper = new StoredEventMapper();
        $event = self::admin('CREATE', 'USER', 'users/u-1');
        foreach (['id', 'time'] as $field) {
            try {
                $mapper->mapAdminEvent(array_diff_key($event, [$field => 0]), 'r');
                self::fail('expected a refusal without ' . $field);
            } catch (UnexpectedValueException $exception) {
                self::assertSame('Stored event has no ' . $field . '.', $exception->getMessage());
            }
        }
    }

    public function testSkipsAdminEventsWithMissingFields(): void
    {
        $mapper = new StoredEventMapper();
        $event = self::admin('CREATE', 'USER', 'users/u-1');

        self::assertNull($mapper->mapAdminEvent(array_diff_key($event, ['resourceType' => 0]), 'r'));
        self::assertNull($mapper->mapAdminEvent(array_diff_key($event, ['operationType' => 0]), 'r'));
        self::assertNull($mapper->mapAdminEvent(['resourcePath' => 5] + $event, 'r'));
        self::assertNull($mapper->mapAdminEvent(array_diff_key($event, ['resourcePath' => 0]), 'r'));
    }

    /**
     * @return iterable<string, array{string, string, string, string|null, string|null}>
     */
    public static function adminPaths(): iterable
    {
        yield 'user path with a trailing slash' => ['CREATE', 'USER', 'users/u-1/', null, null];
        yield 'user path with a prefix' => ['CREATE', 'USER', 'x/users/u-1', null, null];
        yield 'reset password with a suffix' => ['ACTION', 'USER', 'users/u-1/reset-password/x', null, null];
        yield 'reset password with a newline' => ['ACTION', 'USER', "users/u-1/reset-password\n", null, null];
        yield 'reset password not an action' => ['UPDATE', 'USER', 'users/u-1/reset-password', null, null];
        yield 'user action on the user' => ['ACTION', 'USER', 'users/u-1', null, null];
        yield 'role mapping root' => [
            'CREATE', 'REALM_ROLE_MAPPING', 'users/u-1/role-mappings', 'user.roles_changed', 'u-1',
        ];
        yield 'role mapping with a prefix' => ['CREATE', 'REALM_ROLE_MAPPING', 'x/users/u-1/role-mappings', null, null];
        yield 'role mapping with a newline' => ['DELETE', 'CLIENT_ROLE_MAPPING', "users/u/role-mappings\n", null, null];
        yield 'role mapping action' => ['ACTION', 'CLIENT_ROLE_MAPPING', 'users/u-1/role-mappings/realm', null, null];
        yield 'group without id' => ['CREATE', 'GROUP_MEMBERSHIP', 'users/u-1/groups/', null, null];
        yield 'group with a suffix' => ['CREATE', 'GROUP_MEMBERSHIP', 'users/u-1/groups/g/x', null, null];
        yield 'group with a prefix' => ['CREATE', 'GROUP_MEMBERSHIP', 'x/users/u-1/groups/g', null, null];
        yield 'group update' => ['UPDATE', 'GROUP_MEMBERSHIP', 'users/u-1/groups/g', null, null];
    }

    #[DataProvider('adminPaths')]
    public function testMatchesWholeAdminPathsOnly(
        string $operation,
        string $resource,
        string $path,
        ?string $type,
        ?string $userId,
    ): void {
        $envelope = new StoredEventMapper()->mapAdminEvent(self::admin($operation, $resource, $path), 'r');

        self::assertSame($type, $envelope['type'] ?? null);
        self::assertSame($userId, $envelope['userId'] ?? null);
    }

    public function testPublishesTheTablesItQueriesBy(): void
    {
        self::assertCount(9, StoredEventMapper::USER_EVENT_TYPES);
    }

    /**
     * @return array<string, mixed>
     */
    private static function user(string $type, mixed $details = [], int $time = 1_000): array
    {
        return ['id' => 'e-1', 'time' => $time, 'type' => $type, 'realmId' => 'rid', 'userId' => 'u-1',
            'ipAddress' => '203.0.113.7', 'details' => $details];
    }

    /**
     * @return array<string, mixed>
     */
    private static function admin(string $operation, string $resource, string $path): array
    {
        return ['id' => 'a-1', 'time' => 2_000, 'realmId' => 'rid', 'operationType' => $operation,
            'resourceType' => $resource, 'resourcePath' => $path];
    }
}
