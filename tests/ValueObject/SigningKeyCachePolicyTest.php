<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Tests\ValueObject;

use Apacheborys\KeycloakPhpClient\ValueObject\KeycloakClientConfig;
use Apacheborys\KeycloakPhpClient\ValueObject\SigningKeyCachePolicy;
use Assert\InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @phpstan-type PolicyArguments array{
 *     jwksTtl?: int,
 *     refreshInterval?: int,
 *     staleGrace?: int,
 *     discoveryTtl?: int,
 *     refreshAheadRatio?: float,
 *     coldStartWaitMs?: int,
 * }
 */
final class SigningKeyCachePolicyTest extends TestCase
{
    public function testDefaultsFollowAdr0008(): void
    {
        $policy = new SigningKeyCachePolicy();

        self::assertSame(600, $policy->getJwksTtl());
        self::assertSame(30, $policy->getRefreshInterval());
        self::assertSame(3600, $policy->getStaleGrace());
        self::assertSame(3600, $policy->getDiscoveryTtl());
        self::assertSame(0.2, $policy->getRefreshAheadRatio());
        self::assertSame(1000, $policy->getColdStartWaitMs());
    }

    public function testBoundaryValuesAreAccepted(): void
    {
        $low = new SigningKeyCachePolicy(jwksTtl: 60, refreshInterval: 1, staleGrace: 0, discoveryTtl: 60);
        $high = new SigningKeyCachePolicy(
            jwksTtl: 86400,
            refreshInterval: 86400,
            staleGrace: 86400,
            discoveryTtl: 86400,
        );

        self::assertSame(60, $low->getJwksTtl());
        self::assertSame(86400, $high->getRefreshInterval());
    }

    /**
     * @return iterable<string, array{PolicyArguments}>
     */
    public static function invalidPolicies(): iterable
    {
        yield 'ttl below 1 min' => [['jwksTtl' => 59]];
        yield 'ttl above 24 h' => [['jwksTtl' => 86401]];
        yield 'interval zero' => [['refreshInterval' => 0]];
        yield 'interval longer than ttl' => [['jwksTtl' => 60, 'refreshInterval' => 61]];
        yield 'negative grace' => [['staleGrace' => -1]];
        yield 'grace above 24 h' => [['staleGrace' => 86401]];
        yield 'discovery below 1 min' => [['discoveryTtl' => 59]];
        yield 'discovery above 24 h' => [['discoveryTtl' => 86401]];
        yield 'negative refresh-ahead ratio' => [['refreshAheadRatio' => -0.1]];
        yield 'refresh-ahead ratio above half' => [['refreshAheadRatio' => 0.51]];
        yield 'negative cold-start wait' => [['coldStartWaitMs' => -1]];
        yield 'cold-start wait above 5 s' => [['coldStartWaitMs' => 5001]];
    }

    /**
     * @param PolicyArguments $arguments
     */
    #[DataProvider('invalidPolicies')]
    public function testOutOfRangeValuesAreRejected(array $arguments): void
    {
        $this->expectException(InvalidArgumentException::class);

        new SigningKeyCachePolicy(...$arguments);
    }

    public function testClientConfigFallsBackToTheDefaultPolicy(): void
    {
        $config = new KeycloakClientConfig('http://kc.example', 'master', 'backend', 'secret');
        $custom = new SigningKeyCachePolicy(jwksTtl: 120);

        self::assertEquals(new SigningKeyCachePolicy(), $config->getSigningKeyCachePolicy());
        self::assertSame(
            $custom,
            new KeycloakClientConfig(
                'http://kc.example',
                'master',
                'backend',
                'secret',
                signingKeyCachePolicy: $custom,
            )->getSigningKeyCachePolicy(),
        );
    }
}
