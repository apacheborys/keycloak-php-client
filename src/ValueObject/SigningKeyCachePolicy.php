<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\ValueObject;

use Assert\Assert;

/**
 * How long the realm's signing keys and discovery document are trusted (ADR 0008).
 *
 * - jwksTtl: the key set is fresh for this long (60 s – 24 h);
 * - refreshInterval: at most one refresh attempt per realm per interval, whatever triggered it
 *   (1 s – jwksTtl);
 * - staleGrace: how long after expiry the last good set is still used while refreshes fail
 *   (0 – 24 h; 0 disables it);
 * - discoveryTtl: the discovery document is fresh for this long (60 s – 24 h);
 * - refreshAheadRatio: share of each TTL at its end in which lookups refresh early, with a probability
 *   rising towards the TTL, so processes sharing a pool do not all refresh at expiry (0 – 0.5; 0 disables);
 * - coldStartWaitMs: how long a lookup that finds nothing usable waits for another process's refresh
 *   (0 – 5000 ms; 0 disables).
 */
final readonly class SigningKeyCachePolicy
{
    public const int DEFAULT_JWKS_TTL = 600;
    public const int DEFAULT_REFRESH_INTERVAL = 30;
    public const int DEFAULT_STALE_GRACE = 3600;
    public const int DEFAULT_DISCOVERY_TTL = 3600;
    public const float DEFAULT_REFRESH_AHEAD_RATIO = 0.2;
    public const int DEFAULT_COLD_START_WAIT_MS = 1000;

    private const int MIN_TTL = 60;
    private const int MAX_SECONDS = 86400;

    public function __construct(
        private int $jwksTtl = self::DEFAULT_JWKS_TTL,
        private int $refreshInterval = self::DEFAULT_REFRESH_INTERVAL,
        private int $staleGrace = self::DEFAULT_STALE_GRACE,
        private int $discoveryTtl = self::DEFAULT_DISCOVERY_TTL,
        private float $refreshAheadRatio = self::DEFAULT_REFRESH_AHEAD_RATIO,
        private int $coldStartWaitMs = self::DEFAULT_COLD_START_WAIT_MS,
    ) {
        Assert::that($this->jwksTtl, null, 'jwksTtl')->range(self::MIN_TTL, self::MAX_SECONDS);
        Assert::that($this->refreshInterval, null, 'refreshInterval')->range(1, $this->jwksTtl);
        Assert::that($this->staleGrace, null, 'staleGrace')->range(0, self::MAX_SECONDS);
        Assert::that($this->discoveryTtl, null, 'discoveryTtl')->range(self::MIN_TTL, self::MAX_SECONDS);
        Assert::that($this->refreshAheadRatio, null, 'refreshAheadRatio')->range(0.0, 0.5);
        Assert::that($this->coldStartWaitMs, null, 'coldStartWaitMs')->range(0, 5000);
    }

    public function getJwksTtl(): int
    {
        return $this->jwksTtl;
    }

    public function getRefreshInterval(): int
    {
        return $this->refreshInterval;
    }

    public function getStaleGrace(): int
    {
        return $this->staleGrace;
    }

    public function getDiscoveryTtl(): int
    {
        return $this->discoveryTtl;
    }

    public function getRefreshAheadRatio(): float
    {
        return $this->refreshAheadRatio;
    }

    public function getColdStartWaitMs(): int
    {
        return $this->coldStartWaitMs;
    }
}
