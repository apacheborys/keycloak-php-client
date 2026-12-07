<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Service;

interface KeycloakJwtVerificationServiceInterface
{
    /**
     * Verify signature, temporal claims, exact issuer and audience membership.
     *
     * @param list<string> $allowedIssuers Non-empty list of trusted, exact issuer values.
     * @param list<string> $allowedAudiences Non-empty list of accepted resource audiences.
     * @throws \InvalidArgumentException When an allowlist is empty, is not a list or has blank/non-string entries.
     */
    public function verifyJwt(string $jwt, array $allowedIssuers, array $allowedAudiences): bool;
}
