<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Service;

interface KeycloakJwtVerificationServiceInterface
{
    /**
     * Verify signature, temporal claims and the discovery issuer/key binding.
     *
     * This does not enforce the receiving application's allowed issuers or audiences.
     * Use KeycloakJwtAcceptanceServiceInterface when deciding whether to accept a token for an API.
     */
    public function verifyJwt(string $jwt): bool;
}
