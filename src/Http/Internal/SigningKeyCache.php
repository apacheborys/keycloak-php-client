<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Http\Internal;

use Apacheborys\KeycloakPhpClient\DTO\Response\Oidc\JwkDto;
use Apacheborys\KeycloakPhpClient\DTO\Response\Oidc\JwksDto;
use Apacheborys\KeycloakPhpClient\DTO\Response\Oidc\OpenIdConfigurationDto;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakNotFoundException;
use Apacheborys\KeycloakPhpClient\Exception\SigningKeysUnavailableException;
use Apacheborys\KeycloakPhpClient\Http\OidcInteractionHttpClientInterface;
use Apacheborys\KeycloakPhpClient\ValueObject\SigningKeyCachePolicy;
use Closure;
use JsonException;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Realm signing keys and discovery, cached by ADR 0008 (rules 1–10) / TDD-002 §4.2–4.3.
 *
 * The key set and the discovery document follow one algorithm:
 * - an entry per realm, fresh for its TTL; HTTP cache headers are ignored;
 * - at most one refresh attempt per realm per refresh interval, whatever triggered it; the marker lives
 *   in the pool, so the limit holds across processes that share it; a failed explicit refresh (cron,
 *   warm-up) does not hold the interval (Addendum 2);
 * - near the end of the TTL lookups refresh early with a rising probability, so processes sharing a
 *   pool do not all refresh at expiry;
 * - a lookup that finds nothing usable while another process refreshes waits briefly for its result;
 * - when refreshes fail, the last good entry is used until TTL + grace, then lookups fail closed.
 *
 * Freshness is computed from the stored fetch time and the clock; pool expiry only collects garbage.
 *
 * @internal
 */
final readonly class SigningKeyCache
{
    private const string JWKS = 'jwks';
    private const string DISCOVERY = 'configuration';

    private const array PREFIXES = [
        self::JWKS => ['entry' => 'keycloak.jwks.', 'marker' => 'keycloak.jwks_refresh.'],
        self::DISCOVERY => [
            'entry' => 'keycloak.openid_configuration.',
            'marker' => 'keycloak.openid_configuration_refresh.',
        ],
    ];

    private const int POLL_MICROSECONDS = 50_000;

    /** @var Closure(): float */
    private Closure $random;

    /** @var Closure(int): void */
    private Closure $sleep;

    /**
     * @param (Closure(): float)|null $random uniform in [0, 1); injectable for tests
     * @param (Closure(int): void)|null $sleep sleeps the given microseconds; injectable for tests
     */
    public function __construct(
        private OidcInteractionHttpClientInterface $oidcInteraction,
        private CacheItemPoolInterface $cache,
        private SigningKeyCachePolicy $policy,
        private ClockInterface $clock,
        private ?LoggerInterface $logger,
        private string $baseUrl,
        ?Closure $random = null,
        ?Closure $sleep = null,
    ) {
        $this->random = $random ?? static fn(): float => mt_rand() / (mt_getrandmax() + 1);
        $this->sleep = $sleep ?? static function (int $microseconds): void {
            usleep($microseconds);
        };
    }

    /**
     * @throws SigningKeysUnavailableException when no document can be trusted and none was fetched
     * @throws Throwable the last fetch failure, when the document could not be refreshed past its grace
     */
    public function getOpenIdConfiguration(string $realm, bool $allowToUseCache = true): OpenIdConfigurationDto
    {
        if (!$allowToUseCache) {
            return $this->fetchOpenIdConfiguration($realm);
        }

        $failure = null;
        $configuration = $this->obtain(self::DISCOVERY, $realm, null, $failure);
        if ($configuration instanceof OpenIdConfigurationDto) {
            return $configuration;
        }

        throw $failure ?? new SigningKeysUnavailableException(sprintf(
            'No discovery document can be trusted for realm "%s": refresh failed or is in progress elsewhere.',
            $realm,
        ));
    }

    public function findSigningKey(string $realm, string $kid, string $alg): ?JwkDto
    {
        $failure = null;
        $jwks = $this->obtain(
            self::JWKS,
            $realm,
            static fn(object $set): bool => $set instanceof JwksDto && $set->findSigningKey($kid, $alg) === null,
            $failure,
        );

        return $jwks instanceof JwksDto ? $jwks->findSigningKey(kid: $kid, alg: $alg) : null;
    }

    /**
     * The set currently trusted for the realm, refreshed by the same rules as key lookups.
     *
     * @throws SigningKeysUnavailableException when no set can be trusted
     */
    public function getJwks(string $realm): JwksDto
    {
        $failure = null;
        $jwks = $this->obtain(self::JWKS, $realm, null, $failure);

        return $jwks instanceof JwksDto ? $jwks : throw new SigningKeysUnavailableException(
            sprintf('No signing keys can be trusted for realm "%s".', $realm),
            previous: $failure,
        );
    }

    /**
     * Explicit refresh (rule 10, ADR 0008 Addendum 2): refetches discovery and the key set, stores both and
     * starts the refresh interval. A failure propagates and the entries already stored stay as they are; the
     * marker then reports the failure, so waiting processes stop, but does not hold the interval: a cron run
     * or a warm-up that ran before Keycloak was up must not keep requests from fetching.
     */
    public function refreshSigningKeys(string $realm): JwksDto
    {
        $this->writeMarker(self::JWKS, $realm, failed: false);

        try {
            $this->fetchOpenIdConfiguration($realm);

            return $this->fetchJwks($realm);
        } catch (Throwable $exception) {
            $this->writeMarker(self::JWKS, $realm, failed: true, holdsInterval: false);

            throw $exception;
        }
    }

    /**
     * @param (Closure(object): bool)|null $insufficient true when a fresh entry cannot serve this lookup
     *                                                   (a key set without the token's key)
     */
    private function obtain(string $kind, string $realm, ?Closure $insufficient, ?Throwable &$failure): ?object
    {
        $entry = $this->read($kind, $realm);
        $ttl = $this->ttl($kind);

        if ($entry !== null && $this->age($entry) < $ttl) {
            $unknownKey = $insufficient !== null && $insufficient($entry['value']);
            $refreshAhead = !$unknownKey && $this->refreshAheadDue($this->age($entry), $ttl);

            if (($unknownKey || $refreshAhead) && $this->claim($kind, $realm)) {
                return $this->refresh($kind, $realm, $entry, $failure) ?? $entry['value'];
            }

            return $entry['value'];
        }

        if ($this->claim($kind, $realm)) {
            $fresh = $this->refresh($kind, $realm, $entry, $failure);
            if ($fresh !== null) {
                return $fresh;
            }
        } else {
            $entry = $this->waitForOther($kind, $realm, $entry);
        }

        return $entry !== null && $this->withinGrace($kind, $entry) ? $entry['value'] : null;
    }

    /**
     * Rule 8: false before the last `refreshAheadRatio` of the TTL; inside it, true with a probability
     * that rises linearly to 1 at the TTL.
     */
    private function refreshAheadDue(int $age, int $ttl): bool
    {
        $window = $ttl * $this->policy->getRefreshAheadRatio();

        // Before the window the probability is negative, so the draw from [0, 1) never passes.
        return $window > 0.0 && ($this->random)() < ($age - ($ttl - $window)) / $window;
    }

    /**
     * Rule 9: with nothing usable, poll for another process's result until it stores one, reports
     * failure, or the cold-start wait (capped at the refresh interval) is over.
     *
     * @param array{fetched_at: int, value: object}|null $entry
     * @return array{fetched_at: int, value: object}|null
     */
    private function waitForOther(string $kind, string $realm, ?array $entry): ?array
    {
        $waited = 0;
        // A marker whose holder crashed expires after the refresh interval: waiting longer gains nothing.
        $limit = min($this->policy->getColdStartWaitMs(), $this->policy->getRefreshInterval() * 1000) * 1000;

        while (true) {
            $entry = $this->read($kind, $realm) ?? $entry;
            if ($entry !== null && $this->withinGrace($kind, $entry)) {
                return $entry;
            }

            if ($waited >= $limit || $this->markerReportsFailure($kind, $realm)) {
                return $entry;
            }

            $step = min(self::POLL_MICROSECONDS, $limit - $waited);
            ($this->sleep)($step);
            $waited += $step;
        }
    }

    /**
     * @param array{fetched_at: int, value: object}|null $lastGood
     */
    private function refresh(string $kind, string $realm, ?array $lastGood, ?Throwable &$failure): ?object
    {
        try {
            return $kind === self::JWKS ? $this->fetchJwks($realm) : $this->fetchOpenIdConfiguration($realm);
        } catch (Throwable $exception) {
            $failure = $exception;
            $this->writeMarker($kind, $realm, failed: true);
            $this->logger?->warning(
                message: sprintf(
                    'Keycloak %s could not be refreshed; the last good one, if any, is used within its grace period.',
                    $kind === self::JWKS ? 'signing keys' : 'discovery document',
                ),
                context: [
                    'realm' => $realm,
                    'exception_class' => $exception::class,
                    'exception_message' => $exception->getMessage(),
                    'last_good_age_seconds' => $lastGood === null ? null : $this->age($lastGood),
                    'next_attempt_in_seconds' => $this->policy->getRefreshInterval(),
                ],
            );

            return null;
        }
    }

    private function fetchOpenIdConfiguration(string $realm): OpenIdConfigurationDto
    {
        $configuration = $this->oidcInteraction->getOpenIdConfiguration(realm: $realm);
        $this->write(self::DISCOVERY, $realm, $configuration->toArray());

        return $configuration;
    }

    private function fetchJwks(string $realm): JwksDto
    {
        $jwksUri = $this->getOpenIdConfiguration($realm)->getJwksUri();

        try {
            $jwks = $this->oidcInteraction->getJwks(jwksUri: $jwksUri);
        } catch (KeycloakNotFoundException $notFound) {
            $movedUri = $this->fetchOpenIdConfiguration($realm)->getJwksUri();
            if ($movedUri === $jwksUri) {
                throw $notFound;
            }

            $jwks = $this->oidcInteraction->getJwks(jwksUri: $movedUri);
        }

        $this->write(self::JWKS, $realm, $jwks->toArray());

        return $jwks;
    }

    /**
     * Starts the refresh interval. Returns false when an attempt was already made inside it.
     * PSR-6 has no compare-and-set: concurrent processes may each claim once (ADR 0008 rule 2);
     * refresh ahead (rule 8) keeps such coincidences rare.
     */
    private function claim(string $kind, string $realm): bool
    {
        $marker = $this->readMarker($kind, $realm);
        if ($marker !== null && $this->now() - $marker['at'] < $this->policy->getRefreshInterval()) {
            return false;
        }

        $this->writeMarker($kind, $realm, failed: false);

        return true;
    }

    private function markerReportsFailure(string $kind, string $realm): bool
    {
        return $this->readMarker($kind, $realm)['failed'] ?? false;
    }

    /**
     * @return array{at: int, failed: bool}|null
     */
    private function readMarker(string $kind, string $realm): ?array
    {
        $decoded = $this->decode($this->cache->getItem(key: $this->key($kind, 'marker', $realm)));
        if ($decoded === null || !is_int($decoded['at'] ?? null) || !is_bool($decoded['failed'] ?? null)) {
            return null;
        }

        return ['at' => $decoded['at'], 'failed' => $decoded['failed']];
    }

    /**
     * @param bool $holdsInterval false dates the marker one interval back: claim() succeeds at once, while
     *                            waiting processes still read the failure until the item expires
     */
    private function writeMarker(string $kind, string $realm, bool $failed, bool $holdsInterval = true): void
    {
        $at = $this->now() - ($holdsInterval ? 0 : $this->policy->getRefreshInterval());
        $item = $this->cache->getItem(key: $this->key($kind, 'marker', $realm));
        $item->set(value: json_encode(value: ['at' => $at, 'failed' => $failed], flags: JSON_THROW_ON_ERROR));
        $item->expiresAfter(time: $this->policy->getRefreshInterval());
        $this->cache->save(item: $item);
    }

    /**
     * @return array{fetched_at: int, value: object}|null null on a miss or an undecodable value
     */
    private function read(string $kind, string $realm): ?array
    {
        $decoded = $this->decode($this->cache->getItem(key: $this->key($kind, 'entry', $realm)));
        if ($decoded === null || !is_int($decoded['fetched_at'] ?? null) || !is_array($decoded[$kind] ?? null)) {
            return null;
        }

        /** @var array<string, mixed> $data */
        $data = $decoded[$kind];

        try {
            $value = $kind === self::JWKS
                ? JwksDto::fromArray(data: $data)
                : OpenIdConfigurationDto::fromArray(data: $data);
        } catch (Throwable) {
            return null;
        }

        return ['fetched_at' => $decoded['fetched_at'], 'value' => $value];
    }

    /**
     * @param array<mixed> $data
     */
    private function write(string $kind, string $realm, array $data): void
    {
        $item = $this->cache->getItem(key: $this->key($kind, 'entry', $realm));
        $item->set(value: json_encode(
            value: ['fetched_at' => $this->now(), $kind => $data],
            flags: JSON_THROW_ON_ERROR,
        ));
        $item->expiresAfter(time: $this->ttl($kind) + $this->policy->getStaleGrace());
        $this->cache->save(item: $item);
    }

    /**
     * @return array<mixed>|null
     */
    private function decode(CacheItemInterface $item): ?array
    {
        $value = $item->isHit() ? $item->get() : null;
        if (!is_string($value) || $value === '') {
            return null;
        }

        try {
            $decoded = json_decode(json: $value, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param array{fetched_at: int, value: object} $entry
     */
    private function withinGrace(string $kind, array $entry): bool
    {
        return $this->age($entry) < $this->ttl($kind) + $this->policy->getStaleGrace();
    }

    /**
     * @param array{fetched_at: int, value: object} $entry
     */
    private function age(array $entry): int
    {
        return $this->now() - $entry['fetched_at'];
    }

    private function ttl(string $kind): int
    {
        return $kind === self::JWKS ? $this->policy->getJwksTtl() : $this->policy->getDiscoveryTtl();
    }

    private function key(string $kind, string $type, string $realm): string
    {
        return self::PREFIXES[$kind][$type] . sha1(string: $this->baseUrl . '|' . $realm);
    }

    private function now(): int
    {
        return $this->clock->now()->getTimestamp();
    }
}
