<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Event;

use DateTimeImmutable;
use DateTimeZone;
use JsonException;

/**
 * Reads envelope v1 (keycloak-event-delivery docs/envelope-v1.json) into a typed, read-only event.
 *
 * The same body arrives by webhook, SQS and Pub/Sub, and from the stored-event mapper. An unknown type gives
 * UnknownKeycloakEvent, so a newer extension does not break an older consumer; fields this version does not
 * know are ignored for the same reason. Only an unknown specversion or a broken envelope throws.
 */
final readonly class EnvelopeParser
{
    public const string SPEC_VERSION = '1';

    /** Far above the extension's 16 KiB bound, to refuse junk before decoding it. */
    private const int MAX_BYTES = 65_536;

    private const int MAX_DEPTH = 8;

    /** @throws EnvelopeException */
    public function parse(string $json): KeycloakEvent
    {
        if (strlen($json) > self::MAX_BYTES) {
            throw new MalformedEnvelopeException('The envelope is larger than 64 KiB.');
        }

        try {
            $data = json_decode($json, true, self::MAX_DEPTH, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new MalformedEnvelopeException('The envelope is not valid JSON.', previous: $exception);
        }

        if (!is_array($data)) {
            throw new MalformedEnvelopeException('The envelope is not a JSON object.');
        }

        return $this->fromArray($data);
    }

    /**
     * @param array<mixed> $envelope a decoded envelope
     *
     * @throws EnvelopeException
     */
    public function fromArray(array $envelope): KeycloakEvent
    {
        if (!array_key_exists('specversion', $envelope)) {
            throw new MalformedEnvelopeException('The envelope has no specversion.');
        }

        $version = $envelope['specversion'];
        if ($version !== self::SPEC_VERSION) {
            throw new UnsupportedEnvelopeVersionException(is_scalar($version) ? (string) $version : gettype($version));
        }

        if (($envelope['source'] ?? null) !== 'keycloak') {
            throw new MalformedEnvelopeException('The envelope source is not keycloak.');
        }

        $id = self::requiredString($envelope, 'id');
        $type = self::requiredString($envelope, 'type');
        $realm = self::requiredString($envelope, 'realm');
        $occurredAt = self::time(self::requiredString($envelope, 'occurredAt'));
        $userId = self::optionalString($envelope, 'userId');
        $origin = self::origin($envelope['origin'] ?? null);

        return match ($type) {
            UserCreated::TYPE => new UserCreated($id, $realm, $occurredAt, $userId, $origin),
            UserUpdated::TYPE => new UserUpdated(
                $id,
                $realm,
                $occurredAt,
                $userId,
                $origin,
                self::changes($envelope['changes'] ?? []),
            ),
            UserEmailChanged::TYPE => new UserEmailChanged($id, $realm, $occurredAt, $userId, $origin),
            UserEmailVerified::TYPE => new UserEmailVerified($id, $realm, $occurredAt, $userId, $origin),
            UserPasswordChanged::TYPE => new UserPasswordChanged($id, $realm, $occurredAt, $userId, $origin),
            UserDeleted::TYPE => new UserDeleted($id, $realm, $occurredAt, $userId, $origin),
            UserRolesChanged::TYPE => new UserRolesChanged($id, $realm, $occurredAt, $userId, $origin),
            UserGroupsChanged::TYPE => new UserGroupsChanged($id, $realm, $occurredAt, $userId, $origin),
            UserLocked::TYPE => new UserLocked($id, $realm, $occurredAt, $userId, $origin),
            default => new UnknownKeycloakEvent($type, $id, $realm, $occurredAt, $userId, $origin),
        };
    }

    /**
     * @param array<mixed> $envelope
     */
    private static function requiredString(array $envelope, string $field): string
    {
        $value = $envelope[$field] ?? null;
        if (!is_string($value) || $value === '') {
            throw new MalformedEnvelopeException(
                sprintf('The envelope field "%s" must be a non-empty string.', $field),
            );
        }

        return $value;
    }

    /**
     * @param array<mixed> $envelope
     */
    private static function optionalString(array $envelope, string $field): ?string
    {
        if (!array_key_exists($field, $envelope)) {
            return null;
        }

        return self::requiredString($envelope, $field);
    }

    private static function time(string $value): DateTimeImmutable
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?Z$/D', $value) !== 1) {
            throw new MalformedEnvelopeException('The envelope field "occurredAt" is not a UTC date-time.');
        }

        $format = str_contains($value, '.') ? 'Y-m-d\TH:i:s.u\Z' : 'Y-m-d\TH:i:s\Z';
        $time = DateTimeImmutable::createFromFormat($format, $value, new DateTimeZone('UTC'));
        // getLastErrors() is false unless parsing warned, for example of 2026-02-30.
        if ($time === false || DateTimeImmutable::getLastErrors() !== false) {
            throw new MalformedEnvelopeException('The envelope field "occurredAt" is not a valid date.');
        }

        return $time;
    }

    private static function origin(mixed $origin): EventOrigin
    {
        if (!is_array($origin)) {
            throw new MalformedEnvelopeException('The envelope field "origin" must be an object.');
        }

        $kind = is_string($origin['kind'] ?? null) ? EventOriginKind::tryFrom($origin['kind']) : null;
        if ($kind === null) {
            throw new MalformedEnvelopeException('The envelope field "origin.kind" must be user or admin.');
        }

        $keycloakType = $origin['keycloakType'] ?? null;
        if (!is_string($keycloakType) || $keycloakType === '') {
            throw new MalformedEnvelopeException(
                'The envelope field "origin.keycloakType" must be a non-empty string.',
            );
        }

        return new EventOrigin($kind, $keycloakType);
    }

    /**
     * @return list<string>
     */
    private static function changes(mixed $changes): array
    {
        if (!is_array($changes) || !array_is_list($changes)) {
            throw new MalformedEnvelopeException('The envelope field "changes" must be a list of names.');
        }

        $names = [];
        foreach ($changes as $name) {
            if (!is_string($name) || $name === '') {
                throw new MalformedEnvelopeException('The envelope field "changes" must be a list of names.');
            }

            $names[] = $name;
        }

        return $names;
    }
}
