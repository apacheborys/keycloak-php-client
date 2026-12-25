<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Http;

use Apacheborys\KeycloakPhpClient\DTO\Request\Oidc\OidcTokenRequestDto;
use Apacheborys\KeycloakPhpClient\DTO\Response\Oidc\JwkDto;
use Apacheborys\KeycloakPhpClient\DTO\Response\Oidc\JwksDto;
use Apacheborys\KeycloakPhpClient\DTO\Response\Oidc\OidcTokenResponseDto;
use Apacheborys\KeycloakPhpClient\DTO\Response\Oidc\OpenIdConfigurationDto;
use Apacheborys\KeycloakPhpClient\Entity\KeycloakRealm;
use Apacheborys\KeycloakPhpClient\Exception\SigningKeysUnavailableException;

interface KeycloakHttpClientInterface extends
    UserManagementHttpClientInterface,
    RoleManagementHttpClientInterface,
    ClientScopeManagementHttpClientInterface,
    UserProfileManagementHttpClientInterface
{
    /**
     * The realm's discovery document, cached for the signing-key policy's discovery TTL.
     */
    public function getOpenIdConfiguration(string $realm, bool $allowToUseCache = true): OpenIdConfigurationDto;

    /**
     * The key that may verify a token with this `kid` and `alg`, or null (ADR 0008 rules 1–5):
     * served from the realm's cached key set; an unknown `kid` refreshes the set at most once per
     * refresh interval; during an outage the last good set is used within its grace period.
     */
    public function findSigningKey(string $realm, string $kid, string $alg): ?JwkDto;

    /**
     * The key set currently trusted for the realm, refreshed by the same rules.
     *
     * @throws SigningKeysUnavailableException
     */
    public function getJwks(string $realm): JwksDto;

    /**
     * Refetches the realm's discovery document and key set and stores them (ADR 0008 rule 10), for a
     * scheduled command (cron). Run it every TTL / 2 or more often with the pool the web processes use;
     * request paths then never see an expired set. The last good set stays in place on failure, and a
     * failure does not keep request paths from fetching the keys themselves (ADR 0008 Addendum 2).
     *
     * @throws \Throwable when Keycloak cannot be reached or answers with an error
     */
    public function refreshSigningKeys(string $realm): JwksDto;

    /**
     * @return list<KeycloakRealm>
     */
    public function getAvailableRealms(): array;

    public function requestOidcToken(OidcTokenRequestDto $dto): OidcTokenResponseDto;
}
