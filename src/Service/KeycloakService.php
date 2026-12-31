<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Service;

use Apacheborys\KeycloakPhpClient\DTO\PasswordDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Oidc\OidcTokenRequestDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\EnsureUserIdentifierAttributeDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\SearchUsersDto;
use Apacheborys\KeycloakPhpClient\DTO\Response\Oidc\OidcTokenResponseDto;
use Apacheborys\KeycloakPhpClient\Entity\JsonWebToken;
use Apacheborys\KeycloakPhpClient\Entity\KeycloakRealm;
use Apacheborys\KeycloakPhpClient\Entity\KeycloakUser;
use Apacheborys\KeycloakPhpClient\Entity\KeycloakUserInterface;
use Apacheborys\KeycloakPhpClient\Service\Internal\LocalUserMapperResolver;
use Override;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;

final readonly class KeycloakService implements KeycloakServiceInterface
{
    private const string ACCESS_TOKEN_TYPE = 'Bearer';

    public function __construct(
        private KeycloakUserManagementServiceInterface $userManagementService,
        private KeycloakRoleManagementServiceInterface $roleManagementService,
        private KeycloakUserIdentifierAttributeServiceInterface $userIdentifierAttributeService,
        private KeycloakOidcAuthenticationServiceInterface $oidcAuthenticationService,
        private KeycloakJwtVerificationServiceInterface $jwtVerificationService,
        private KeycloakRealmServiceInterface $realmService,
        private LocalUserMapperResolver $mapperResolver,
        private ?LoggerInterface $logger = null,
    ) {}

    #[Override]
    public function createUser(KeycloakUserInterface $localUser, PasswordDto $passwordDto): KeycloakUser
    {
        return $this->withRoles(
            localUser: $localUser,
            createdUser: $this->userManagementService->createUser(localUser: $localUser, passwordDto: $passwordDto),
        );
    }

    #[Override]
    public function createUserWithoutPassword(
        KeycloakUserInterface $localUser,
        ?array $requiredActions = null,
    ): KeycloakUser {
        return $this->withRoles(
            localUser: $localUser,
            createdUser: $this->userManagementService->createUserWithoutPassword(
                localUser: $localUser,
                requiredActions: $requiredActions,
            ),
        );
    }

    /**
     * Gives a user just created the local user's roles, and reads it back with them.
     */
    private function withRoles(KeycloakUserInterface $localUser, KeycloakUser $createdUser): KeycloakUser
    {
        $this->roleManagementService->synchronizeRolesOnUserCreation(localUser: $localUser, createdUser: $createdUser);

        $mapper = $this->mapperResolver->resolveForUser(localUser: $localUser);
        $realm = $mapper->getRealm(localUser: $localUser);

        return $this->userManagementService->findUserById(
            realm: $realm,
            userId: Uuid::fromString($createdUser->getKeycloakId()),
        );
    }

    /**
     * @return list<KeycloakUser>
     */
    #[Override]
    public function searchUsers(SearchUsersDto $dto): array
    {
        return $this->userManagementService->searchUsers(dto: $dto);
    }

    #[Override]
    public function findUser(KeycloakUserInterface $localUser): KeycloakUser
    {
        return $this->userManagementService->findUser(localUser: $localUser);
    }

    #[Override]
    public function findUsersByLocalId(KeycloakUserInterface $localUser): array
    {
        return $this->userManagementService->findUsersByLocalId(localUser: $localUser);
    }

    #[Override]
    public function findUserById(string $realm, UuidInterface $userId): KeycloakUser
    {
        return $this->userManagementService->findUserById(realm: $realm, userId: $userId);
    }

    #[Override]
    public function updateUser(
        KeycloakUserInterface $oldUserVersion,
        KeycloakUserInterface $newUserVersion,
    ): KeycloakUser {
        $updatedUser = $this->userManagementService->updateUser(
            oldUserVersion: $oldUserVersion,
            newUserVersion: $newUserVersion,
        );

        $this->roleManagementService->synchronizeRolesOnUserUpdate(
            oldUserVersion: $oldUserVersion,
            newUserVersion: $newUserVersion,
        );

        $mapper = $this->mapperResolver->resolveForUserPair(
            oldUserVersion: $oldUserVersion,
            newUserVersion: $newUserVersion,
        );
        $realm = $mapper->getRealm(localUser: $newUserVersion);

        return $this->userManagementService->findUserById(
            realm: $realm,
            userId: Uuid::fromString($updatedUser->getKeycloakId()),
        );
    }

    #[Override]
    public function deleteUser(KeycloakUserInterface $user): void
    {
        $this->userManagementService->deleteUser(user: $user);
    }

    #[Override]
    public function ensureUserIdentifierAttribute(
        string $realm,
        EnsureUserIdentifierAttributeDto $dto,
    ): void {
        $this->userIdentifierAttributeService->ensureUserIdentifierAttribute(
            realm: $realm,
            dto: $dto,
        );
    }

    /**
     * @return list<KeycloakRealm>
     */
    #[Override]
    public function getAvailableRealms(): array
    {
        return $this->realmService->getAvailableRealms();
    }

    #[Override]
    public function verifyJwt(string $jwt, array $allowedIssuers, array $allowedAudiences): bool
    {
        $this->validateAllowlist($allowedIssuers, 'allowedIssuers');
        $this->validateAllowlist($allowedAudiences, 'allowedAudiences');
        $jwtFingerprint = sha1(string: $jwt);

        try {
            $token = JsonWebToken::fromRawToken(rawToken: $jwt);
        } catch (\Throwable) {
            $this->logger?->debug('JWT acceptance failed: unable to parse token.', [
                'jwt_fingerprint' => $jwtFingerprint,
                'reason' => 'token_parse_failed',
            ]);

            return false;
        }

        if (!in_array($token->getPayload()->getIss(), $allowedIssuers, true)) {
            $this->logger?->debug('JWT acceptance failed: issuer is not allowed.', [
                'jwt_fingerprint' => $jwtFingerprint,
                'reason' => 'issuer_not_allowed',
            ]);

            return false;
        }

        // Keycloak signs ID tokens with the same key and issuer, and their audience is the client: only an access
        // token (typ "Bearer") is accepted here.
        if ($token->getPayload()->getTyp() !== self::ACCESS_TOKEN_TYPE) {
            $this->logger?->debug('JWT acceptance failed: token type is not allowed.', [
                'jwt_fingerprint' => $jwtFingerprint,
                'reason' => 'token_type_not_allowed',
            ]);

            return false;
        }

        if (!$this->verifyAudience($token, $allowedAudiences)) {
            $this->logger?->debug('JWT acceptance failed: audience is not allowed.', [
                'jwt_fingerprint' => $jwtFingerprint,
                'reason' => 'audience_not_allowed',
            ]);

            return false;
        }

        return $this->jwtVerificationService->verifyJwt(jwt: $jwt);
    }

    /**
     * @param list<string> $values
     */
    private function validateAllowlist(array $values, string $parameterName): void
    {
        if ($values === [] || !array_is_list($values)) {
            throw new \InvalidArgumentException($parameterName . ' must be a non-empty list of non-empty strings.');
        }

        foreach ($values as $value) {
            if (!is_string($value) || trim($value) === '') {
                throw new \InvalidArgumentException($parameterName . ' must be a non-empty list of non-empty strings.');
            }
        }
    }

    /**
     * @param list<string> $allowedAudiences
     */
    private function verifyAudience(JsonWebToken $token, array $allowedAudiences): bool
    {
        return array_any(
            $token->getPayload()->getAud(),
            static fn(string $audience): bool => in_array($audience, $allowedAudiences, true),
        );
    }

    #[Override]
    public function loginUser(KeycloakUserInterface $user, string $plainPassword): OidcTokenResponseDto
    {
        return $this->oidcAuthenticationService->loginUser(user: $user, plainPassword: $plainPassword);
    }

    #[Override]
    public function refreshToken(OidcTokenRequestDto $dto): OidcTokenResponseDto
    {
        return $this->oidcAuthenticationService->refreshToken(dto: $dto);
    }
}
