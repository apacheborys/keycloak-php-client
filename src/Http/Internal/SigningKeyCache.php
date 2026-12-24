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
use JsonException;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Realm signing keys and discovery, cached by ADR 0008 / TDD-002 §4.2–4.3.
 *
 * - One key-set entry per realm, fresh for the policy's TTL; HTTP cache headers are ignored.
 * - At most one refresh attempt per realm per refresh interval, whatever triggered it. The marker
 *   lives in the pool, so the limit holds across processes that share it.
 * - When a refresh fails, the last good set is used until TTL + grace, then lookups fail closed.
 *
 * Freshness is computed from the stored fetch time and the clock; pool expiry only collects garbage.
 *
 * @internal
 */
final readonly class SigningKeyCache
{
    private const string JWKS_PREFIX = 'keycloak.jwks.';
    private const string REFRESH_PREFIX = 'keycloak.jwks_refresh.';
    private const string DISCOVERY_PREFIX = 'keycloak.openid_configuration.';
    private const string DISCOVERY_REFRESH_PREFIX = 'keycloak.openid_configuration_refresh.';

    public function __construct(
        private OidcInteractionHttpClientInterface $oidcInteraction,
        private CacheItemPoolInterface $cache,
        private SigningKeyCachePolicy $policy,
        private ClockInterface $clock,
        private ?LoggerInterface $logger,
        private string $baseUrl,
    ) {
    }

    /**
     * Discovery follows the same rules as the key set: fresh for its TTL, at most one refresh attempt
     * per interval, and the last good document within the grace period while refreshes fail. The
     * verifier asks for it on every request, so without these rules an outage longer than the
     * discovery TTL would turn every request into a failing call to Keycloak.
     *
     * @throws SigningKeysUnavailableException when no document can be trusted and none may be fetched
     */
    public function getOpenIdConfiguration(string $realm, bool $allowToUseCache = true): OpenIdConfigurationDto
    {
        $key = self::DISCOVERY_PREFIX . $this->scope($realm);
        if (!$allowToUseCache) {
            return $this->fetchOpenIdConfiguration($realm, $key);
        }

        $entry = $this->readEntry($key, 'configuration');
        $cached = $entry === null ? null : $this->decodeConfiguration($entry['data']);
        $age = $entry === null ? null : $this->now() - $entry['fetched_at'];
        $withinGrace = $cached !== null
            && $age < $this->policy->getDiscoveryTtl() + $this->policy->getStaleGrace();

        if ($cached !== null && $age < $this->policy->getDiscoveryTtl()) {
            return $cached;
        }

        if (!$this->claimRefresh(self::DISCOVERY_REFRESH_PREFIX, $realm)) {
            return $withinGrace ? $cached : throw new SigningKeysUnavailableException(sprintf(
                'No discovery document can be trusted for realm "%s": refresh failed or is rate-limited.',
                $realm,
            ));
        }

        try {
            return $this->fetchOpenIdConfiguration($realm, $key);
        } catch (Throwable $exception) {
            if (!$withinGrace) {
                throw $exception;
            }

            $this->logger?->warning(
                message: 'Keycloak discovery document could not be refreshed; the last good one is used '
                    . 'within its grace period.',
                context: [
                    'realm' => $realm,
                    'exception_class' => $exception::class,
                    'exception_message' => $exception->getMessage(),
                    'last_good_age_seconds' => $age,
                    'next_attempt_in_seconds' => $this->policy->getRefreshInterval(),
                ],
            );

            return $cached;
        }
    }

    public function findSigningKey(string $realm, string $kid, string $alg): ?JwkDto
    {
        $set = $this->readSet($realm);

        if ($set !== null && $this->isFresh($set)) {
            $key = $set['jwks']->findSigningKey(kid: $kid, alg: $alg);
            if ($key instanceof JwkDto || !$this->claimRefresh(self::REFRESH_PREFIX, $realm)) {
                return $key;
            }

            return $this->refresh($realm, $set)?->findSigningKey(kid: $kid, alg: $alg);
        }

        return $this->usableSet($realm, $set)?->findSigningKey(kid: $kid, alg: $alg);
    }

    /**
     * The set currently trusted for the realm, refreshed by the same rules as key lookups.
     *
     * @throws SigningKeysUnavailableException when no set can be trusted
     */
    public function getJwks(string $realm): JwksDto
    {
        $set = $this->readSet($realm);
        if ($set !== null && $this->isFresh($set)) {
            return $set['jwks'];
        }

        return $this->usableSet($realm, $set) ?? throw new SigningKeysUnavailableException(
            sprintf('No signing keys can be trusted for realm "%s": refresh failed or is rate-limited.', $realm),
        );
    }

    /**
     * Expired or missing set: refresh if this caller may, otherwise use what another caller stored,
     * otherwise the last good set within grace.
     *
     * @param array{fetched_at: int, jwks: JwksDto}|null $set
     */
    private function usableSet(string $realm, ?array $set): ?JwksDto
    {
        if ($this->claimRefresh(self::REFRESH_PREFIX, $realm)) {
            $fresh = $this->refresh($realm, $set);
            if ($fresh instanceof JwksDto) {
                return $fresh;
            }
        } else {
            $set = $this->readSet($realm) ?? $set;
            if ($set !== null && $this->isFresh($set)) {
                return $set['jwks'];
            }
        }

        $graceEnds = $this->policy->getJwksTtl() + $this->policy->getStaleGrace();

        return $set !== null && $this->now() - $set['fetched_at'] < $graceEnds ? $set['jwks'] : null;
    }

    /**
     * @param array{fetched_at: int, jwks: JwksDto}|null $lastGood
     */
    private function refresh(string $realm, ?array $lastGood): ?JwksDto
    {
        try {
            $jwks = $this->fetchJwks($realm);
        } catch (Throwable $exception) {
            $this->logger?->warning(
                message: 'Keycloak signing keys could not be refreshed; '
                    . 'the last good set, if any, is used within its grace period.',
                context: [
                    'realm' => $realm,
                    'exception_class' => $exception::class,
                    'exception_message' => $exception->getMessage(),
                    'last_good_age_seconds' => $lastGood === null ? null : $this->now() - $lastGood['fetched_at'],
                    'next_attempt_in_seconds' => $this->policy->getRefreshInterval(),
                ],
            );

            return null;
        }

        $this->writeEntry(
            key: self::JWKS_PREFIX . $this->scope($realm),
            field: 'jwks',
            data: $jwks->toArray(),
            lifetime: $this->policy->getJwksTtl() + $this->policy->getStaleGrace(),
        );

        return $jwks;
    }

    private function fetchOpenIdConfiguration(string $realm, string $key): OpenIdConfigurationDto
    {
        $configuration = $this->oidcInteraction->getOpenIdConfiguration(realm: $realm);
        $this->writeEntry(
            key: $key,
            field: 'configuration',
            data: $configuration->toArray(),
            lifetime: $this->policy->getDiscoveryTtl() + $this->policy->getStaleGrace(),
        );

        return $configuration;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function decodeConfiguration(array $data): ?OpenIdConfigurationDto
    {
        try {
            return OpenIdConfigurationDto::fromArray(data: $data);
        } catch (Throwable) {
            return null;
        }
    }

    private function fetchJwks(string $realm): JwksDto
    {
        $jwksUri = $this->getOpenIdConfiguration($realm)->getJwksUri();

        try {
            return $this->oidcInteraction->getJwks(jwksUri: $jwksUri);
        } catch (KeycloakNotFoundException $notFound) {
            $movedUri = $this->getOpenIdConfiguration($realm, allowToUseCache: false)->getJwksUri();
            if ($movedUri === $jwksUri) {
                throw $notFound;
            }

            return $this->oidcInteraction->getJwks(jwksUri: $movedUri);
        }
    }

    /**
     * Starts the refresh interval. Returns false when an attempt was already made inside it.
     * PSR-6 has no compare-and-set: concurrent processes may each claim once (ADR 0008 rule 2).
     */
    private function claimRefresh(string $prefix, string $realm): bool
    {
        $item = $this->cache->getItem(key: $prefix . $this->scope($realm));
        $attemptedAt = $item->isHit() ? $item->get() : null;
        $now = $this->now();

        if (is_int($attemptedAt) && $now - $attemptedAt < $this->policy->getRefreshInterval()) {
            return false;
        }

        $item->set(value: $now);
        $item->expiresAfter(time: $this->policy->getRefreshInterval());
        $this->cache->save(item: $item);

        return true;
    }

    /**
     * @return array{fetched_at: int, jwks: JwksDto}|null
     */
    private function readSet(string $realm): ?array
    {
        $entry = $this->readEntry(self::JWKS_PREFIX . $this->scope($realm), 'jwks');
        if ($entry === null) {
            return null;
        }

        try {
            return ['fetched_at' => $entry['fetched_at'], 'jwks' => JwksDto::fromArray(data: $entry['data'])];
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param array{fetched_at: int, jwks: JwksDto} $set
     */
    private function isFresh(array $set): bool
    {
        return $this->now() - $set['fetched_at'] < $this->policy->getJwksTtl();
    }

    /**
     * @return array{fetched_at: int, data: array<string, mixed>}|null
     */
    private function readEntry(string $key, string $field): ?array
    {
        $item = $this->cache->getItem(key: $key);
        $value = $item->isHit() ? $item->get() : null;
        if (!is_string($value) || $value === '') {
            return null;
        }

        try {
            $decoded = json_decode(json: $value, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (!is_array($decoded) || !is_int($decoded['fetched_at'] ?? null) || !is_array($decoded[$field] ?? null)) {
            return null;
        }

        /** @var array<string, mixed> $data */
        $data = $decoded[$field];

        return ['fetched_at' => $decoded['fetched_at'], 'data' => $data];
    }

    /**
     * @param array<mixed> $data
     */
    private function writeEntry(string $key, string $field, array $data, int $lifetime): void
    {
        $item = $this->cache->getItem(key: $key);
        $item->set(value: json_encode(
            value: ['fetched_at' => $this->now(), $field => $data],
            flags: JSON_THROW_ON_ERROR,
        ));
        $item->expiresAfter(time: $lifetime);
        $this->cache->save(item: $item);
    }

    private function scope(string $realm): string
    {
        return sha1(string: $this->baseUrl . '|' . $realm);
    }

    private function now(): int
    {
        return $this->clock->now()->getTimestamp();
    }
}
