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
 * - discoveryTtl: the discovery document is fresh for this long (60 s – 24 h).
 */
final readonly class SigningKeyCachePolicy
{
    public const int DEFAULT_JWKS_TTL = 600;
    public const int DEFAULT_REFRESH_INTERVAL = 30;
    public const int DEFAULT_STALE_GRACE = 3600;
    public const int DEFAULT_DISCOVERY_TTL = 3600;

    private const int MIN_TTL = 60;
    private const int MAX_SECONDS = 86400;

    public function __construct(
        private int $jwksTtl = self::DEFAULT_JWKS_TTL,
        private int $refreshInterval = self::DEFAULT_REFRESH_INTERVAL,
        private int $staleGrace = self::DEFAULT_STALE_GRACE,
        private int $discoveryTtl = self::DEFAULT_DISCOVERY_TTL,
    ) {
        Assert::that($this->jwksTtl, null, 'jwksTtl')->range(self::MIN_TTL, self::MAX_SECONDS);
        Assert::that($this->refreshInterval, null, 'refreshInterval')->range(1, $this->jwksTtl);
        Assert::that($this->staleGrace, null, 'staleGrace')->range(0, self::MAX_SECONDS);
        Assert::that($this->discoveryTtl, null, 'discoveryTtl')->range(self::MIN_TTL, self::MAX_SECONDS);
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
}
