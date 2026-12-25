<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Tests\E2E;

use Apacheborys\KeycloakPhpClient\Cache\InMemoryCachePool;
use Apacheborys\KeycloakPhpClient\Entity\JsonWebToken;
use Apacheborys\KeycloakPhpClient\Http\KeycloakHttpClientFactory;
use Apacheborys\KeycloakPhpClient\Service\KeycloakJwtVerificationService;
use Apacheborys\KeycloakPhpClient\Tests\E2E\Support\E2EStand;
use Apacheborys\KeycloakPhpClient\Tests\E2E\Support\E2ETestCase;
use Apacheborys\KeycloakPhpClient\Tests\Support\Clock\MutableClock;
use Apacheborys\KeycloakPhpClient\Tests\Support\Http\NativePsr18Client;
use Apacheborys\KeycloakPhpClient\Tests\Support\Http\SimpleRequestFactory;
use Apacheborys\KeycloakPhpClient\Tests\Support\Http\SimpleStreamFactory;
use Apacheborys\KeycloakPhpClient\ValueObject\SigningKeyCachePolicy;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;

/**
 * After the realm's signing key is rotated and the old one removed, a token signed with the old key
 * stops verifying once the key-set TTL has passed, and a token signed with the new key verifies
 * (ADR 0008, EPIC-003 AC3). The cache clock is simulated; Keycloak, its key endpoints and the tokens
 * are real. Rotating keys needs an administrator, so this runs in provisioned mode only.
 */
#[Group('e2e')]
final class SigningKeyRotationE2ETest extends E2ETestCase
{
    public function testRotatedAndRemovedKeyStopsVerifyingAfterTheTtl(): void
    {
        $admin = E2EStand::administrator();
        if ($admin === null) {
            self::markTestSkipped('Rotating realm keys needs an administrator: provisioned mode only.');
        }

        $realm = self::$config->realm;
        $clock = new MutableClock(new DateTimeImmutable());
        $verifier = new KeycloakJwtVerificationService(new KeycloakHttpClientFactory()->create(
            config: self::$config->toClientConfig(),
            httpClient: new NativePsr18Client(),
            requestFactory: new SimpleRequestFactory(),
            streamFactory: new SimpleStreamFactory(),
            cache: new InMemoryCachePool(),
            clock: $clock,
        ));

        $oldToken = self::createTokenProvider()->getAccessToken()->getRawToken();
        $oldKid = JsonWebToken::fromRawToken($oldToken)->getHeader()->getKid();
        self::assertTrue($verifier->verifyJwt($oldToken), 'baseline: the current key verifies');

        $realmId = $admin->json('GET', "/admin/realms/{$realm}")['id'] ?? null;
        self::assertIsString($realmId);
        $oldProviderId = self::providerOf($admin->json('GET', "/admin/realms/{$realm}/keys"), $oldKid);

        $admin->request('POST', "/admin/realms/{$realm}/components", [
            'name' => self::resourceName('rotated-rsa'),
            'providerId' => 'rsa-generated',
            'providerType' => 'org.keycloak.keys.KeyProvider',
            'parentId' => $realmId,
            'config' => ['priority' => ['1000'], 'algorithm' => ['RS256'], 'active' => ['true'], 'enabled' => ['true']],
        ], expect: 201);
        $admin->request('DELETE', "/admin/realms/{$realm}/components/{$oldProviderId}", expect: 204);

        $newToken = self::createTokenProvider()->getAccessToken()->getRawToken();
        self::assertNotSame($oldKid, JsonWebToken::fromRawToken($newToken)->getHeader()->getKid());

        $clock->advance(60);
        self::assertTrue(
            $verifier->verifyJwt($oldToken),
            'within the TTL the cached set is trusted (bounded by design)',
        );

        $clock->advance(SigningKeyCachePolicy::DEFAULT_JWKS_TTL);
        self::assertFalse($verifier->verifyJwt($oldToken), 'after the TTL the removed key is no longer trusted');
        self::assertTrue($verifier->verifyJwt($newToken), 'the new key verifies');
    }

    /**
     * @param array<mixed> $keys GET /admin/realms/{realm}/keys
     */
    private static function providerOf(array $keys, string $kid): string
    {
        foreach (is_array($keys['keys'] ?? null) ? $keys['keys'] : [] as $key) {
            if (is_array($key) && ($key['kid'] ?? null) === $kid && is_string($key['providerId'] ?? null)) {
                return $key['providerId'];
            }
        }

        throw new RuntimeException("No key provider found for kid {$kid}.");
    }
}
