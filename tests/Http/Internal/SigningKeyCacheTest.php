<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Tests\Http\Internal;

use Apacheborys\KeycloakPhpClient\DTO\Response\Oidc\JwksDto;
use Apacheborys\KeycloakPhpClient\DTO\Response\Oidc\OpenIdConfigurationDto;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakErrorContext;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakNotFoundException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakServerException;
use Apacheborys\KeycloakPhpClient\Exception\SigningKeysUnavailableException;
use Apacheborys\KeycloakPhpClient\Http\Internal\SigningKeyCache;
use Apacheborys\KeycloakPhpClient\Cache\InMemoryCachePool;
use Apacheborys\KeycloakPhpClient\Tests\Support\Clock\MutableClock;
use Apacheborys\KeycloakPhpClient\Tests\Support\Log\CollectingLogger;
use Apacheborys\KeycloakPhpClient\Tests\Support\Oidc\CountingOidcInteraction;
use Apacheborys\KeycloakPhpClient\ValueObject\SigningKeyCachePolicy;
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

    private function cache(?SigningKeyCachePolicy $policy = null, string $baseUrl = self::BASE_URL): SigningKeyCache
    {
        return new SigningKeyCache(
            oidcInteraction: $this->oidc,
            cache: $this->pool,
            policy: $policy ?? new SigningKeyCachePolicy(),
            clock: $this->clock,
            logger: $this->logger,
            baseUrl: $baseUrl,
        );
    }

    private static function set(string ...$kids): JwksDto
    {
        return JwksDto::fromArray([
            'keys' => array_map(
                static fn (string $kid): array => [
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
