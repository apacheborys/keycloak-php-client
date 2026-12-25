<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Tests\Http\Internal;

use Apacheborys\KeycloakPhpClient\Cache\InMemoryCachePool;
use Apacheborys\KeycloakPhpClient\DTO\Response\Oidc\JwksDto;
use Apacheborys\KeycloakPhpClient\DTO\Response\Oidc\OpenIdConfigurationDto;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakErrorContext;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakNotFoundException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakServerException;
use Apacheborys\KeycloakPhpClient\Exception\SigningKeysUnavailableException;
use Apacheborys\KeycloakPhpClient\Http\Internal\SigningKeyCache;
use Apacheborys\KeycloakPhpClient\Tests\Support\Clock\MutableClock;
use Apacheborys\KeycloakPhpClient\Tests\Support\Log\CollectingLogger;
use Apacheborys\KeycloakPhpClient\Tests\Support\Oidc\CountingOidcInteraction;
use Apacheborys\KeycloakPhpClient\ValueObject\SigningKeyCachePolicy;
use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * ADR 0008 rules 1–4 and 6, with a counting OIDC fake and a mutable clock (TDD-002 §5).
 */
final class SigningKeyCacheTest extends TestCase
{
    private const string BASE_URL = 'http://kc.example';
    private const string JWKS_URI = 'http://kc.example/realms/app/protocol/openid-connect/certs';

    private CountingOidcInteraction $oidc;
    private InMemoryCachePool $pool;
    private MutableClock $clock;
    private CollectingLogger $logger;
    private int $sleptMicroseconds = 0;

    protected function setUp(): void
    {
        $this->oidc = new CountingOidcInteraction();
        $this->oidc->answerDiscovery(self::discovery(self::JWKS_URI));
        $this->pool = new InMemoryCachePool();
        $this->clock = new MutableClock();
        $this->logger = new CollectingLogger();
    }

    public function testWarmCacheMakesNoCall(): void
    {
        $this->oidc->answerJwks(self::set('k1'));
        $cache = $this->cache();

        self::assertNotNull($cache->findSigningKey('app', 'k1', 'RS256'));
        $this->clock->advance(599);
        for ($i = 0; $i < 10; $i++) {
            self::assertNotNull($cache->findSigningKey('app', 'k1', 'RS256'));
        }

        self::assertSame(1, $this->oidc->jwksCalls());
        self::assertSame(1, $this->oidc->discoveryCalls);
    }

    public function testDistinctUnknownKidsInsideOneIntervalCauseAtMostOneFetch(): void
    {
        $this->oidc->answerJwks(self::set('k1'));
        $cache = $this->cache();
        $cache->findSigningKey('app', 'k1', 'RS256');
        $this->clock->advance(30);

        for ($i = 0; $i < 20; $i++) {
            self::assertNull($cache->findSigningKey('app', 'forged-' . $i, 'RS256'));
        }

        self::assertSame(2, $this->oidc->jwksCalls(), 'initial fetch plus one refresh for the first unknown kid');

        $this->clock->advance(30);
        self::assertNull($cache->findSigningKey('app', 'forged-again', 'RS256'));
        self::assertSame(3, $this->oidc->jwksCalls(), 'a new interval allows one more refresh');
    }

    public function testUnknownKidInsideTheFirstIntervalIsRejectedWithoutCall(): void
    {
        $this->oidc->answerJwks(self::set('k1'));
        $cache = $this->cache();
        $cache->findSigningKey('app', 'k1', 'RS256');

        self::assertNull($cache->findSigningKey('app', 'k2', 'RS256'));
        self::assertSame(1, $this->oidc->jwksCalls());
    }

    public function testUnknownKidAfterTheIntervalPicksUpANewKey(): void
    {
        $this->oidc->answerJwks(self::set('k1'), self::set('k1', 'k2'));
        $cache = $this->cache();
        $cache->findSigningKey('app', 'k1', 'RS256');
        $this->clock->advance(31);

        self::assertNotNull($cache->findSigningKey('app', 'k2', 'RS256'));
        self::assertNotNull($cache->findSigningKey('app', 'k1', 'RS256'));
        self::assertSame(2, $this->oidc->jwksCalls());
    }

    public function testExpiryCausesExactlyOneFetchAndTheNewSetIsUsed(): void
    {
        $this->oidc->answerJwks(self::set('old'), self::set('new'));
        $cache = $this->cache();
        self::assertNotNull($cache->findSigningKey('app', 'old', 'RS256'));

        $this->clock->advance(600);
        self::assertNull($cache->findSigningKey('app', 'old', 'RS256'));
        self::assertNotNull($cache->findSigningKey('app', 'new', 'RS256'));

        self::assertSame(2, $this->oidc->jwksCalls());
    }

    public function testFailedRefreshServesTheLastGoodSetWithinGraceAndRetriesOncePerInterval(): void
    {
        $this->oidc->answerJwks(self::set('k1'), self::outage(), self::outage(), self::set('k1'));
        $cache = $this->cache();
        $cache->findSigningKey('app', 'k1', 'RS256');

        $this->clock->advance(600);
        for ($i = 0; $i < 10; $i++) {
            self::assertNotNull($cache->findSigningKey('app', 'k1', 'RS256'), 'stale set within grace');
        }
        self::assertSame(2, $this->oidc->jwksCalls());
        self::assertCount(1, $this->logger->recordsAt('warning'));

        $this->clock->advance(30);
        self::assertNotNull($cache->findSigningKey('app', 'k1', 'RS256'));
        self::assertSame(3, $this->oidc->jwksCalls());
        self::assertCount(2, $this->logger->recordsAt('warning'));

        $this->clock->advance(30);
        self::assertNotNull($cache->findSigningKey('app', 'k1', 'RS256'));
        self::assertSame(4, $this->oidc->jwksCalls(), 'recovered');
        self::assertCount(2, $this->logger->recordsAt('warning'));
    }

    public function testVerificationFailsClosedAfterTheGracePeriod(): void
    {
        $this->oidc->answerJwks(self::set('k1'), self::outage());
        $cache = $this->cache();
        $cache->findSigningKey('app', 'k1', 'RS256');

        $this->clock->advance(600 + 3599);
        self::assertNotNull($cache->findSigningKey('app', 'k1', 'RS256'));

        $this->clock->advance(1);
        self::assertNull($cache->findSigningKey('app', 'k1', 'RS256'));
    }

    public function testZeroGraceFailsClosedRightAfterExpiry(): void
    {
        $this->oidc->answerJwks(self::set('k1'), self::outage());
        $cache = $this->cache(new SigningKeyCachePolicy(staleGrace: 0));
        $cache->findSigningKey('app', 'k1', 'RS256');

        $this->clock->advance(600);
        self::assertNull($cache->findSigningKey('app', 'k1', 'RS256'));
    }

    public function testColdCacheDuringAnOutageAsksKeycloakOncePerInterval(): void
    {
        $this->oidc->answerJwks(self::outage());
        $cache = $this->cache();

        for ($i = 0; $i < 5; $i++) {
            self::assertNull($cache->findSigningKey('app', 'k1', 'RS256'));
        }

        self::assertSame(1, $this->oidc->jwksCalls());
        self::assertCount(1, $this->logger->recordsAt('warning'));
    }

    public function testFailedRefreshForAnUnknownKidKeepsTheFreshSet(): void
    {
        $this->oidc->answerJwks(self::set('k1'), self::outage());
        $cache = $this->cache();
        $cache->findSigningKey('app', 'k1', 'RS256');
        $this->clock->advance(31);

        self::assertNull($cache->findSigningKey('app', 'k2', 'RS256'));
        self::assertNotNull($cache->findSigningKey('app', 'k1', 'RS256'));
        self::assertSame(2, $this->oidc->jwksCalls());
    }

    public function testTheIntervalHoldsAcrossCacheInstancesSharingAPool(): void
    {
        $this->oidc->answerJwks(self::set('k1'));
        $this->cache()->findSigningKey('app', 'k1', 'RS256');

        $otherProcess = $this->cache();
        self::assertNotNull($otherProcess->findSigningKey('app', 'k1', 'RS256'));
        self::assertNull($otherProcess->findSigningKey('app', 'k2', 'RS256'));

        self::assertSame(1, $this->oidc->jwksCalls());
    }

    public function testCacheEntriesAreScopedByBaseUrlAndRealm(): void
    {
        $this->oidc->answerJwks(self::set('k1'));
        $this->cache()->findSigningKey('app', 'k1', 'RS256');

        $this->cache(baseUrl: 'http://other.example')->findSigningKey('app', 'k1', 'RS256');
        $this->cache()->findSigningKey('other-realm', 'k1', 'RS256');

        self::assertSame(3, $this->oidc->jwksCalls());
    }

    public function testUndecodableCachedValueCountsAsAMiss(): void
    {
        $this->oidc->answerJwks(self::set('k1'));
        $cache = $this->cache();
        $cache->findSigningKey('app', 'k1', 'RS256');
        foreach (['keycloak.jwks.', 'keycloak.jwks_refresh.'] as $prefix) {
            $item = $this->pool->getItem($prefix . sha1(self::BASE_URL . '|app'));
            $item->set('{not json');
            $this->pool->save($item);
        }

        self::assertNotNull($cache->findSigningKey('app', 'k1', 'RS256'));
        self::assertSame(2, $this->oidc->jwksCalls());
    }

    public function testDiscoveryIsCachedForItsOwnTtl(): void
    {
        $cache = $this->cache();

        $cache->getOpenIdConfiguration('app');
        $this->clock->advance(3599);
        $cache->getOpenIdConfiguration('app');
        self::assertSame(1, $this->oidc->discoveryCalls);

        $this->clock->advance(1);
        $cache->getOpenIdConfiguration('app');
        self::assertSame(2, $this->oidc->discoveryCalls);

        $cache->getOpenIdConfiguration('app', allowToUseCache: false);
        self::assertSame(3, $this->oidc->discoveryCalls);
    }

    public function testDiscoveryOutageServesTheLastGoodDocumentWithinGraceOncePerInterval(): void
    {
        $this->oidc->answerDiscovery(self::discovery(self::JWKS_URI), self::outage());
        $cache = $this->cache();
        $cache->getOpenIdConfiguration('app');

        $this->clock->advance(3600);
        for ($i = 0; $i < 10; $i++) {
            self::assertSame(self::JWKS_URI, $cache->getOpenIdConfiguration('app')->getJwksUri());
        }
        self::assertSame(2, $this->oidc->discoveryCalls, 'one retry per refresh interval');
        self::assertCount(1, $this->logger->recordsAt('warning'));

        $this->clock->advance(30);
        $cache->getOpenIdConfiguration('app');
        self::assertSame(3, $this->oidc->discoveryCalls);

        $this->clock->advance(3600);
        try {
            $cache->getOpenIdConfiguration('app');
            self::fail('past the grace period discovery must fail closed');
        } catch (KeycloakServerException) {
            // Fails closed with the cause of the last attempt.
        }

        $this->expectException(SigningKeysUnavailableException::class);
        $cache->getOpenIdConfiguration('app'); // inside the interval: no request, nothing to serve
    }

    public function testVerificationPathSurvivesAnOutageLongerThanTheDiscoveryTtl(): void
    {
        $this->oidc->answerDiscovery(self::discovery(self::JWKS_URI), self::outage());
        $this->oidc->answerJwks(self::set('k1'), self::outage());
        $cache = $this->cache(new SigningKeyCachePolicy(jwksTtl: 3600, discoveryTtl: 600));
        $cache->getOpenIdConfiguration('app');
        $cache->findSigningKey('app', 'k1', 'RS256');

        $this->clock->advance(3600);
        for ($i = 0; $i < 20; $i++) {
            // The verifier asks for discovery (issuer check), then for the key, on every request.
            $cache->getOpenIdConfiguration('app');
            self::assertNotNull($cache->findSigningKey('app', 'k1', 'RS256'));
        }

        self::assertLessThanOrEqual(3, $this->oidc->discoveryCalls + $this->oidc->jwksCalls() - 2);
    }

    public function testJwks404RefetchesDiscoveryOnceAndUsesTheNewUri(): void
    {
        $movedUri = 'http://kc.example/realms/app/certs-v2';
        $this->oidc->answerDiscovery(self::discovery(self::JWKS_URI), self::discovery($movedUri));
        $this->oidc->answerJwks(self::notFound(), self::set('k1'));
        $cache = $this->cache();

        self::assertNotNull($cache->findSigningKey('app', 'k1', 'RS256'));
        self::assertSame([self::JWKS_URI, $movedUri], $this->oidc->requestedJwksUris);
        self::assertSame(2, $this->oidc->discoveryCalls);
    }

    public function testJwks404WithAnUnchangedUriIsAFailure(): void
    {
        $this->oidc->answerJwks(self::notFound());
        $cache = $this->cache();

        self::assertNull($cache->findSigningKey('app', 'k1', 'RS256'));
        self::assertSame(1, $this->oidc->jwksCalls());
        self::assertSame(2, $this->oidc->discoveryCalls);
    }

    public function testGetJwksReturnsTheTrustedSetAndThrowsWhenNoneIsUsable(): void
    {
        $this->oidc->answerJwks(self::set('k1', 'k2'), self::outage());
        $cache = $this->cache(new SigningKeyCachePolicy(staleGrace: 0));

        self::assertCount(2, $cache->getJwks('app')->getKeys());
        self::assertCount(2, $cache->getJwks('app')->getKeys());
        self::assertSame(1, $this->oidc->jwksCalls());

        $this->clock->advance(600);
        $this->expectException(SigningKeysUnavailableException::class);
        $cache->getJwks('app');
    }

    /**
     * @param (Closure(): float)|null $random defaults to 1.0: refresh ahead never fires
     * @param (Closure(int): void)|null $sleep defaults to counting sleeps without waiting
     */
    public function testNoRefreshAheadBeforeTheWindow(): void
    {
        $this->oidc->answerJwks(self::set('k1'));
        $cache = $this->cache(random: static fn(): float => 0.0);
        $cache->findSigningKey('app', 'k1', 'RS256');

        $this->clock->advance(480);
        self::assertNotNull($cache->findSigningKey('app', 'k1', 'RS256'));

        self::assertSame(1, $this->oidc->jwksCalls());
    }

    public function testRefreshAheadInsideTheWindowServesTheFreshSetAndStoresTheNewOne(): void
    {
        $this->oidc->answerJwks(self::set('k1'), self::set('k1', 'k2'));
        $cache = $this->cache(random: static fn(): float => 0.0);
        $cache->findSigningKey('app', 'k1', 'RS256');

        $this->clock->advance(481);
        self::assertNotNull($cache->findSigningKey('app', 'k1', 'RS256'));
        self::assertNotNull($cache->findSigningKey('app', 'k2', 'RS256'), 'new set stored');
        self::assertSame(2, $this->oidc->jwksCalls());

        $this->clock->advance(599);
        self::assertNotNull($cache->findSigningKey('app', 'k1', 'RS256'), 'the TTL restarted at the early refresh');
    }

    public function testRefreshAheadProbabilityRisesAcrossTheWindow(): void
    {
        $this->oidc->answerJwks(self::set('k1'));
        $cache = $this->cache(random: static fn(): float => 0.5);
        $cache->findSigningKey('app', 'k1', 'RS256');

        $this->clock->advance(510); // (510 - 480) / 120 = 0.25
        $cache->findSigningKey('app', 'k1', 'RS256');
        self::assertSame(1, $this->oidc->jwksCalls());

        $this->clock->advance(31); // 0.51
        $cache->findSigningKey('app', 'k1', 'RS256');
        self::assertSame(2, $this->oidc->jwksCalls());
    }

    public function testFailedRefreshAheadKeepsTheFreshSet(): void
    {
        $this->oidc->answerJwks(self::set('k1'), self::outage());
        $cache = $this->cache(random: static fn(): float => 0.0);
        $cache->findSigningKey('app', 'k1', 'RS256');

        $this->clock->advance(500);
        for ($i = 0; $i < 10; $i++) {
            self::assertNotNull($cache->findSigningKey('app', 'k1', 'RS256'));
        }

        self::assertSame(2, $this->oidc->jwksCalls());
        self::assertCount(1, $this->logger->recordsAt('warning'));
    }

    public function testZeroRatioDisablesRefreshAhead(): void
    {
        $this->oidc->answerJwks(self::set('k1'));
        $cache = $this->cache(new SigningKeyCachePolicy(refreshAheadRatio: 0.0), random: static fn(): float => 0.0);
        $cache->findSigningKey('app', 'k1', 'RS256');

        $this->clock->advance(599);
        $cache->findSigningKey('app', 'k1', 'RS256');

        self::assertSame(1, $this->oidc->jwksCalls());
    }

    public function testManyLookupsFromManyProcessesSpreadRefreshesWithoutAnExpiry(): void
    {
        mt_srand(8);
        $random = static fn(): float => mt_rand() / mt_getrandmax();
        $this->oidc->answerJwks(self::set('k1'));
        $processes = array_map(fn(): SigningKeyCache => $this->cache(random: $random), range(1, 8));
        $processes[0]->findSigningKey('app', 'k1', 'RS256');

        for ($second = 1; $second <= 1800; $second++) {
            $this->clock->advance(1);
            self::assertLessThan(600, $this->setAge(), 'refreshed ahead: the shared set never reaches expiry');
            foreach ($processes as $process) {
                self::assertNotNull($process->findSigningKey('app', 'k1', 'RS256'));
            }
        }

        // 30 minutes, TTL 10 min: about one refresh per TTL, each one inside the refresh-ahead window.
        self::assertGreaterThanOrEqual(3, $this->oidc->jwksCalls() - 1);
        self::assertLessThanOrEqual(4, $this->oidc->jwksCalls() - 1);
    }

    public function testWaitingProcessPicksUpTheSetAnotherProcessStores(): void
    {
        $this->oidc->answerJwks(self::set('k1'));
        $this->holdMarker('keycloak.openid_configuration_refresh.');
        $this->holdMarker('keycloak.jwks_refresh.');
        $winner = new CountingOidcInteraction();
        $winner->answerDiscovery(self::discovery(self::JWKS_URI));
        $winner->answerJwks(self::set('k1'));
        $sleeps = 0;
        $cache = $this->cache(sleep: function () use (&$sleeps, $winner): void {
            if (++$sleeps === 2) {
                $this->cache(oidc: $winner)->refreshSigningKeys('app'); // the "other process" finishes
            }
        });

        self::assertNotNull($cache->findSigningKey('app', 'k1', 'RS256'));
        self::assertSame(0, $this->oidc->jwksCalls(), 'the loser never asked Keycloak');
        self::assertSame(2, $sleeps);
    }

    public function testDiscoveryColdStartWaitsForTheOtherProcessToo(): void
    {
        $this->holdMarker('keycloak.openid_configuration_refresh.');
        $winner = new CountingOidcInteraction();
        $winner->answerDiscovery(self::discovery(self::JWKS_URI));
        $cache = $this->cache(sleep: function () use ($winner): void {
            $this->cache(oidc: $winner)->getOpenIdConfiguration('app', allowToUseCache: false);
        });

        self::assertSame(self::JWKS_URI, $cache->getOpenIdConfiguration('app')->getJwksUri());
        self::assertSame(0, $this->oidc->discoveryCalls);
    }

    public function testWaitingStopsAtOnceWhenTheOtherRefreshFailed(): void
    {
        $this->holdMarker('keycloak.jwks_refresh.', failed: true);
        $this->holdMarker('keycloak.openid_configuration_refresh.', failed: true);
        $cache = $this->cache();

        self::assertNull($cache->findSigningKey('app', 'k1', 'RS256'));
        self::assertSame(0, $this->sleptMicroseconds);
        self::assertSame(0, $this->oidc->jwksCalls() + $this->oidc->discoveryCalls);
    }

    public function testWaitingGivesUpAfterTheColdStartWait(): void
    {
        $this->holdMarker('keycloak.openid_configuration_refresh.');
        $cache = $this->cache(new SigningKeyCachePolicy(coldStartWaitMs: 300));

        try {
            $cache->getOpenIdConfiguration('app');
            self::fail('no document and no permission to fetch');
        } catch (SigningKeysUnavailableException) {
        }

        self::assertSame(300_000, $this->sleptMicroseconds);
    }

    public function testWaitIsCappedAtTheRefreshIntervalBecauseAStuckMarkerExpiresThen(): void
    {
        $this->holdMarker('keycloak.openid_configuration_refresh.');
        $cache = $this->cache(new SigningKeyCachePolicy(refreshInterval: 1, coldStartWaitMs: 5000));

        try {
            $cache->getOpenIdConfiguration('app');
        } catch (SigningKeysUnavailableException) {
        }

        self::assertSame(1_000_000, $this->sleptMicroseconds);
    }

    public function testZeroColdStartWaitDoesNotWait(): void
    {
        $this->holdMarker('keycloak.jwks_refresh.');
        $this->oidc->answerJwks(self::set('k1'));
        $cache = $this->cache(new SigningKeyCachePolicy(coldStartWaitMs: 0));

        self::assertNull($cache->findSigningKey('app', 'k1', 'RS256'));
        self::assertSame(0, $this->sleptMicroseconds);
    }

    public function testScheduledRefreshKeepsRequestPathsOffKeycloak(): void
    {
        $this->oidc->answerJwks(self::set('k1'));
        $cache = $this->cache();

        for ($run = 0; $run < 6; $run++) {
            $cache->refreshSigningKeys('app');           // cron, every 5 min
            for ($i = 0; $i < 300; $i += 10) {
                self::assertNotNull($cache->findSigningKey('app', 'k1', 'RS256'));
                $cache->getOpenIdConfiguration('app');
                $this->clock->advance(10);
            }
        }

        self::assertSame(6, $this->oidc->jwksCalls(), 'one fetch per scheduled run, none from requests');
        self::assertSame(6, $this->oidc->discoveryCalls);
    }

    public function testFailedScheduledRefreshThrowsAndKeepsTheLastGoodSet(): void
    {
        $this->oidc->answerJwks(self::set('k1'), self::outage());
        $cache = $this->cache();
        $cache->refreshSigningKeys('app');
        $this->clock->advance(300);

        try {
            $cache->refreshSigningKeys('app');
            self::fail('a failed scheduled refresh must be reported');
        } catch (KeycloakServerException) {
        }

        self::assertNotNull($cache->findSigningKey('app', 'k1', 'RS256'));
        self::assertNull($cache->findSigningKey('app', 'k2', 'RS256'));
        self::assertNull($cache->findSigningKey('app', 'k3', 'RS256'));
        self::assertSame(
            3,
            $this->oidc->jwksCalls(),
            'the failed run did not hold the interval: one request tried, and that attempt started it',
        );
    }

    public function testFailedWarmUpDoesNotBlockTheFirstRequestOnceKeycloakIsBack(): void
    {
        $this->oidc->answerJwks(self::outage(), self::set('k1'));
        $cache = $this->cache();

        try {
            $cache->refreshSigningKeys('app');           // warm-up before Keycloak is up
            self::fail('a failed warm-up must be reported');
        } catch (KeycloakServerException) {
        }

        $this->clock->advance(5);                        // well inside the refresh interval
        self::assertNotNull($cache->findSigningKey('app', 'k1', 'RS256'));
        self::assertNotNull($cache->findSigningKey('app', 'k1', 'RS256'));
        self::assertSame(0, $this->sleptMicroseconds, 'the failed marker does not make requests wait');
        self::assertSame(2, $this->oidc->jwksCalls(), 'one failed warm-up, one request fetch');
    }

    public function testFailedExplicitRefreshStillStopsWaitingProcessesAtOnce(): void
    {
        $this->oidc->answerJwks(self::outage());
        $cache = $this->cache();

        try {
            $cache->refreshSigningKeys('app');
        } catch (KeycloakServerException) {
        }

        $marker = $this->pool->getItem('keycloak.jwks_refresh.' . sha1(self::BASE_URL . '|app'));
        self::assertTrue($marker->isHit(), 'waiting processes still read the failure');
        self::assertStringContainsString('"failed":true', (string) $marker->get());
    }

    public function testTheDefaultDrawIsUniformInTheHalfOpenUnitInterval(): void
    {
        $random = new \ReflectionProperty(SigningKeyCache::class, 'random')->getValue(new SigningKeyCache(
            oidcInteraction: $this->oidc,
            cache: $this->pool,
            policy: new SigningKeyCachePolicy(),
            clock: $this->clock,
            logger: null,
            baseUrl: self::BASE_URL,
        ));
        self::assertInstanceOf(Closure::class, $random);

        mt_srand(3);
        $draws = array_map(static fn(): mixed => $random(), range(1, 2000));
        foreach ($draws as $draw) {
            self::assertIsFloat($draw);
            self::assertGreaterThanOrEqual(0.0, $draw);
            self::assertLessThan(1.0, $draw);
        }
        self::assertEqualsWithDelta(0.5, array_sum($draws) / count($draws), 0.05);
    }

    public function testAnExplicitRefreshHoldsTheIntervalAndReportsSuccess(): void
    {
        $this->oidc->answerJwks(self::set('k1'), self::set('k1', 'k2'));
        $cache = $this->cache();

        $cache->refreshSigningKeys('app');

        self::assertNull($cache->findSigningKey('app', 'k2', 'RS256'), 'the refresh started the interval');
        self::assertSame(1, $this->oidc->jwksCalls());
        self::assertStringContainsString('"failed":false', $this->markerValue('keycloak.jwks_refresh.'));
    }

    public function testARequestPathFailureIsReportedToWaitingProcessesAndLogged(): void
    {
        $this->oidc->answerJwks(self::outage());
        $cache = $this->cache();

        self::assertNull($cache->findSigningKey('app', 'k1', 'RS256'));

        self::assertStringContainsString('"failed":true', $this->markerValue('keycloak.jwks_refresh.'));
        $warnings = $this->logger->recordsAt('warning');
        self::assertCount(1, $warnings);
        self::assertStringStartsWith('Keycloak signing keys could not be refreshed', $warnings[0]['message']);
        self::assertSame('app', $warnings[0]['context']['realm'] ?? null);
        self::assertSame(KeycloakServerException::class, $warnings[0]['context']['exception_class'] ?? null);
        self::assertIsString($warnings[0]['context']['exception_message'] ?? null);
        self::assertArrayHasKey('last_good_age_seconds', $warnings[0]['context']);
        self::assertNull($warnings[0]['context']['last_good_age_seconds']);
        self::assertSame(30, $warnings[0]['context']['next_attempt_in_seconds'] ?? null);
    }

    public function testADiscoveryFailureNamesTheDiscoveryDocument(): void
    {
        $oidc = new CountingOidcInteraction();
        $oidc->answerDiscovery(self::outage());
        $cache = $this->cache(oidc: $oidc);

        try {
            $cache->getOpenIdConfiguration('app');
            self::fail('the failure is rethrown when nothing usable is stored');
        } catch (KeycloakServerException) {
        }

        $warnings = $this->logger->recordsAt('warning');
        self::assertCount(1, $warnings);
        self::assertStringStartsWith('Keycloak discovery document could not be refreshed', $warnings[0]['message']);
    }

    public function testASuccessfulClaimTellsOthersToWait(): void
    {
        $this->oidc->answerJwks(self::set('k1'));

        $this->cache()->findSigningKey('app', 'k1', 'RS256');

        self::assertStringContainsString('"failed":false', $this->markerValue('keycloak.jwks_refresh.'));
    }

    public function testAClaimHoldsTheIntervalFromTheSecondItWasMade(): void
    {
        $this->oidc->answerJwks(self::set('k1'), self::set('k1', 'k2'));
        $cache = $this->cache(new SigningKeyCachePolicy(refreshInterval: 1));

        $cache->findSigningKey('app', 'k1', 'RS256');
        self::assertNull($cache->findSigningKey('app', 'k2', 'RS256'), 'same second: inside the interval');
        self::assertSame(1, $this->oidc->jwksCalls());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function unusableStoredValues(): iterable
    {
        yield 'marker time is not an integer' => ['keycloak.jwks_refresh.', '{"at":"now","failed":false}'];
        yield 'marker failure flag is not a boolean' => ['keycloak.jwks_refresh.', '{"at":1767225600,"failed":"no"}'];
        yield 'entry time is not an integer' => ['keycloak.jwks.', '{"fetched_at":"now","jwks":{"keys":[]}}'];
        yield 'entry has no key set' => ['keycloak.jwks.', '{"fetched_at":1767225600,"jwks":"none"}'];
    }

    /**
     * A malformed marker counts as no marker and a malformed entry as a miss: either way the key set is fetched.
     */
    #[DataProvider('unusableStoredValues')]
    public function testIgnoresAnUnusableStoredValue(string $prefix, string $json): void
    {
        $item = $this->pool->getItem($prefix . sha1(self::BASE_URL . '|app'));
        $item->set($json);
        $this->pool->save($item);
        $this->oidc->answerJwks(self::set('k1'));

        self::assertNotNull($this->cache()->findSigningKey('app', 'k1', 'RS256'));
        self::assertSame(1, $this->oidc->jwksCalls());
        self::assertSame(0, $this->sleptMicroseconds);
    }

    public function testAWaitingProcessPrefersTheNewSetOverAnExpiredOne(): void
    {
        $this->oidc->answerJwks(self::set('k1'));
        $this->cache()->findSigningKey('app', 'k1', 'RS256');
        $this->clock->advance(600 + 3600 + 1);         // past TTL and grace
        $this->holdMarker('keycloak.jwks_refresh.');
        $winner = new CountingOidcInteraction();
        $winner->answerDiscovery(self::discovery(self::JWKS_URI));
        $winner->answerJwks(self::set('k2'));
        $cache = $this->cache(sleep: function () use ($winner): void {
            $this->cache(oidc: $winner)->refreshSigningKeys('app');
        });

        self::assertNotNull($cache->findSigningKey('app', 'k2', 'RS256'));
    }

    public function testTheLastPollSleepsOnlyTheRemainderOfTheWait(): void
    {
        $this->holdMarker('keycloak.openid_configuration_refresh.');
        $cache = $this->cache(new SigningKeyCachePolicy(coldStartWaitMs: 120));

        try {
            $cache->getOpenIdConfiguration('app');
        } catch (SigningKeysUnavailableException) {
        }

        self::assertSame(120_000, $this->sleptMicroseconds);
    }

    public function testStoredItemsExpireForGarbageCollection(): void
    {
        $this->oidc->answerJwks(self::set('k1'));
        $before = new \DateTimeImmutable();
        $this->cache()->findSigningKey('app', 'k1', 'RS256');

        $expiry = fn(string $prefix): \DateTimeImmutable => $this->expiresAt($prefix);
        self::assertEqualsWithDelta($before->getTimestamp() + 30, $expiry('keycloak.jwks_refresh.')->getTimestamp(), 2);
        self::assertEqualsWithDelta($before->getTimestamp() + 600 + 3600, $expiry('keycloak.jwks.')->getTimestamp(), 2);
    }

    private function markerValue(string $prefix): string
    {
        $item = $this->pool->getItem($prefix . sha1(self::BASE_URL . '|app'));
        self::assertTrue($item->isHit());
        $value = $item->get();
        self::assertIsString($value);

        return $value;
    }

    private function expiresAt(string $prefix): \DateTimeImmutable
    {
        $item = $this->pool->getItem($prefix . sha1(self::BASE_URL . '|app'));
        $expiresAt = new \ReflectionProperty($item, 'expiresAt')->getValue($item);
        self::assertInstanceOf(\DateTimeImmutable::class, $expiresAt);

        return $expiresAt;
    }

    private function cache(
        ?SigningKeyCachePolicy $policy = null,
        string $baseUrl = self::BASE_URL,
        ?Closure $random = null,
        ?Closure $sleep = null,
        ?CountingOidcInteraction $oidc = null,
    ): SigningKeyCache {
        return new SigningKeyCache(
            oidcInteraction: $oidc ?? $this->oidc,
            cache: $this->pool,
            policy: $policy ?? new SigningKeyCachePolicy(),
            clock: $this->clock,
            logger: $this->logger,
            baseUrl: $baseUrl,
            random: $random ?? static fn(): float => 1.0,
            sleep: $sleep ?? function (int $microseconds): void {
                $this->sleptMicroseconds += $microseconds;
            },
        );
    }

    private function setAge(): int
    {
        $key = 'keycloak.jwks.' . sha1(self::BASE_URL . '|app');
        $stored = json_decode((string) $this->pool->getItem($key)->get(), true);
        self::assertIsArray($stored);
        self::assertIsInt($stored['fetched_at']);

        return $this->clock->now()->getTimestamp() - $stored['fetched_at'];
    }

    /**
     * Another process holds the refresh marker (rule 2), optionally reporting a failed refresh.
     */
    private function holdMarker(string $prefix, bool $failed = false): void
    {
        $item = $this->pool->getItem($prefix . sha1(self::BASE_URL . '|app'));
        $item->set(json_encode(
            ['at' => $this->clock->now()->getTimestamp(), 'failed' => $failed],
            JSON_THROW_ON_ERROR,
        ));
        $this->pool->save($item);
    }

    private static function set(string ...$kids): JwksDto
    {
        return JwksDto::fromArray([
            'keys' => array_map(
                static fn(string $kid): array => [
                    'kty' => 'RSA',
                    'kid' => $kid,
                    'use' => 'sig',
                    'alg' => 'RS256',
                    'n' => 'sXchDaQebHnPiGvyDOAT4saGEUetSyo9MKLOoWFsueri23bOdgWp4Dy1Wl',
                    'e' => 'AQAB',
                ],
                $kids,
            ),
        ]);
    }

    private static function discovery(string $jwksUri): OpenIdConfigurationDto
    {
        return new OpenIdConfigurationDto(issuer: self::BASE_URL . '/realms/app', jwksUri: $jwksUri);
    }

    private static function outage(): KeycloakServerException
    {
        return new KeycloakServerException(new KeycloakErrorContext('GET', self::JWKS_URI, 503));
    }

    private static function notFound(): KeycloakNotFoundException
    {
        return new KeycloakNotFoundException(new KeycloakErrorContext('GET', self::JWKS_URI, 404));
    }
}
