<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Event;

use DateTimeImmutable;
use DateTimeZone;
use UnexpectedValueException;

/**
 * Maps Keycloak's stored events, as its Admin API returns them, to envelope v1 with the same table as the
 * keycloak-event-delivery listener (TDD-004 §4.6, ADR 0015). The two stay in step through the shared mapping
 * vectors (docs/mapping-vectors.json in keycloak-event-delivery).
 *
 * Stored events carry personal data: IP addresses, usernames, and in UPDATE_PROFILE the old and new values.
 * Only ids, Keycloak's type names and changed field names leave this class.
 */
final readonly class StoredEventMapper
{
    /** Envelope types by Keycloak user event type. */
    public const array USER_EVENT_TYPES = [
        'REGISTER' => UserCreated::TYPE,
        'UPDATE_PROFILE' => UserUpdated::TYPE,
        'UPDATE_EMAIL' => UserEmailChanged::TYPE,
        'VERIFY_EMAIL' => UserEmailVerified::TYPE,
        'UPDATE_PASSWORD' => UserPasswordChanged::TYPE,
        'UPDATE_CREDENTIAL' => UserPasswordChanged::TYPE,
        'DELETE_ACCOUNT' => UserDeleted::TYPE,
        'USER_DISABLED_BY_TEMPORARY_LOCKOUT' => UserLocked::TYPE,
        'USER_DISABLED_BY_PERMANENT_LOCKOUT' => UserLocked::TYPE,
    ];

    /** The admin event resource types the table maps. */
    public const array ADMIN_RESOURCE_TYPES = ['USER', 'REALM_ROLE_MAPPING', 'CLIENT_ROLE_MAPPING', 'GROUP_MEMBERSHIP'];

    private const array PROFILE_FIELDS = ['first_name' => 'firstName', 'last_name' => 'lastName', 'email' => 'email'];
    private const string UPDATED_PREFIX = 'updated_';

    /** The listener's bound: over it, changes are left out (TDD-004 §4.2). */
    private const int MAX_PAYLOAD_BYTES = 16_384;

    /**
     * @param array<mixed> $event one item of GET /admin/realms/{realm}/events
     *
     * @return array<string, mixed>|null the envelope, or null when the table does not map the event
     *
     * @throws UnexpectedValueException when the event has no id, time or type
     */
    public function mapUserEvent(array $event, string $realm): ?array
    {
        $id = self::id($event);
        $time = self::time($event);
        $keycloakType = $event['type'] ?? null;
        if (!is_string($keycloakType) || $keycloakType === '') {
            throw new UnexpectedValueException(sprintf('Stored event %s has no type.', $id));
        }

        $type = self::USER_EVENT_TYPES[$keycloakType] ?? null;
        if ($type === null) {
            return null;
        }

        $details = is_array($event['details'] ?? null) ? $event['details'] : [];
        if ($keycloakType === 'UPDATE_CREDENTIAL' && ($details['credential_type'] ?? null) !== 'password') {
            return null;
        }

        $userId = $event['userId'] ?? null;

        return self::envelope(
            id: $id,
            type: $type,
            realm: $realm,
            time: $time,
            userId: is_string($userId) && $userId !== '' ? $userId : null,
            changes: $type === UserUpdated::TYPE ? self::changedFields($details) : [],
            kind: EventOriginKind::User,
            keycloakType: $keycloakType,
        );
    }

    /**
     * @param array<mixed> $event one item of GET /admin/realms/{realm}/admin-events
     *
     * @return array<string, mixed>|null the envelope, or null when the table does not map the event
     *
     * @throws UnexpectedValueException when the event has no id or time
     */
    public function mapAdminEvent(array $event, string $realm): ?array
    {
        $id = self::id($event);
        $time = self::time($event);
        $resource = $event['resourceType'] ?? null;
        $operation = $event['operationType'] ?? null;
        $path = $event['resourcePath'] ?? '';
        if (!is_string($resource) || !is_string($operation) || !is_string($path)) {
            return null;
        }

        $match = self::adminMatch($resource, $operation, $path);
        if ($match === null) {
            return null;
        }

        [$type, $userId] = $match;

        return self::envelope(
            id: $id,
            type: $type,
            realm: $realm,
            time: $time,
            userId: $userId,
            changes: [],
            kind: EventOriginKind::Admin,
            keycloakType: $operation . ':' . $resource,
        );
    }

    /**
     * @return array{string, string}|null the envelope type and the user id
     */
    private static function adminMatch(string $resource, string $operation, string $path): ?array
    {
        $membership = $operation === 'CREATE' || $operation === 'DELETE';

        return match ($resource) {
            'USER' => self::adminUserMatch($operation, $path),
            'REALM_ROLE_MAPPING', 'CLIENT_ROLE_MAPPING' => $membership
                && preg_match('#^users/([^/]+)/role-mappings(/.*)?$#D', $path, $m) === 1
                ? [UserRolesChanged::TYPE, $m[1]]
                : null,
            'GROUP_MEMBERSHIP' => $membership && preg_match('#^users/([^/]+)/groups/[^/]+$#', $path, $m) === 1
                ? [UserGroupsChanged::TYPE, $m[1]]
                : null,
            default => null,
        };
    }

    /**
     * @return array{string, string}|null
     */
    private static function adminUserMatch(string $operation, string $path): ?array
    {
        if (preg_match('#^users/([^/]+)$#', $path, $m) === 1) {
            $type = match ($operation) {
                'CREATE' => UserCreated::TYPE,
                'UPDATE' => UserUpdated::TYPE,
                'DELETE' => UserDeleted::TYPE,
                default => null,
            };

            return $type === null ? null : [$type, $m[1]];
        }

        if ($operation === 'ACTION' && preg_match('#^users/([^/]+)/reset-password$#D', $path, $m) === 1) {
            return [UserPasswordChanged::TYPE, $m[1]];
        }

        return null;
    }

    /**
     * Field names from updated_* detail keys; the values are never read.
     *
     * @param array<mixed> $details
     *
     * @return list<string>
     */
    private static function changedFields(array $details): array
    {
        $names = [];
        foreach (array_keys($details) as $key) {
            $key = (string) $key;
            if (str_starts_with($key, self::UPDATED_PREFIX) && strlen($key) > strlen(self::UPDATED_PREFIX)) {
                $name = substr($key, strlen(self::UPDATED_PREFIX));
                $names[] = self::PROFILE_FIELDS[$name] ?? $name;
            }
        }

        $names = array_unique($names);
        sort($names, SORT_STRING);

        return $names;
    }

    /**
     * @param list<string> $changes
     *
     * @return array<string, mixed>
     */
    private static function envelope(
        string $id,
        string $type,
        string $realm,
        int $time,
        ?string $userId,
        array $changes,
        EventOriginKind $kind,
        string $keycloakType,
    ): array {
        $occurredAt = DateTimeImmutable::createFromFormat('U.v', sprintf('%d.%03d', intdiv($time, 1000), $time % 1000));
        assert($occurredAt instanceof DateTimeImmutable);

        $envelope = [
            'specversion' => EnvelopeParser::SPEC_VERSION,
            'id' => $id,
            'type' => $type,
            'source' => 'keycloak',
            'realm' => $realm,
            'occurredAt' => $occurredAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z'),
        ];
        if ($userId !== null) {
            $envelope['userId'] = $userId;
        }

        if ($changes !== []) {
            $envelope['changes'] = $changes;
        }

        $envelope['origin'] = ['kind' => $kind->value, 'keycloakType' => $keycloakType];

        if ($changes !== [] && strlen(self::json($envelope)) > self::MAX_PAYLOAD_BYTES) {
            unset($envelope['changes']);
        }

        return $envelope;
    }

    /**
     * @param array<string, mixed> $envelope
     */
    private static function json(array $envelope): string
    {
        return json_encode($envelope, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param array<mixed> $event
     */
    private static function id(array $event): string
    {
        $id = $event['id'] ?? null;
        if (!is_string($id) || $id === '') {
            throw new UnexpectedValueException('Stored event has no id.');
        }

        return $id;
    }

    /**
     * @param array<mixed> $event
     */
    private static function time(array $event): int
    {
        $time = $event['time'] ?? null;
        if (!is_int($time) || $time < 0) {
            throw new UnexpectedValueException('Stored event has no time.');
        }

        return $time;
    }
}
