<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Service;

use Apacheborys\KeycloakPhpClient\DTO\PasswordDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\CreateUserDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\DeleteUserDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\GetUserByIdDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\ResetUserPasswordDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\SearchUsersDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\UpdateUserDto;
use Apacheborys\KeycloakPhpClient\Entity\KeycloakUser;
use Apacheborys\KeycloakPhpClient\Entity\KeycloakUserInterface;
use Apacheborys\KeycloakPhpClient\Http\KeycloakHttpClientInterface;
use Apacheborys\KeycloakPhpClient\Model\KeycloakCredential;
use Apacheborys\KeycloakPhpClient\Service\Internal\KeycloakUserLookup;
use Apacheborys\KeycloakPhpClient\Service\Internal\LocalUserIdentifier;
use Apacheborys\KeycloakPhpClient\Service\Internal\LocalUserMapperResolver;
use Apacheborys\KeycloakPhpClient\ValueObject\KeycloakCredentialType;
use Apacheborys\KeycloakPhpClient\ValueObject\KeycloakRequiredAction;
use LogicException;
use Override;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\UuidInterface;

final readonly class KeycloakUserManagementService implements
    KeycloakUserManagementServiceInterface
{
    public function __construct(
        private KeycloakHttpClientInterface $httpClient,
        private LocalUserMapperResolver $mapperResolver,
        private KeycloakUserLookup $userLookup,
        private ?LoggerInterface $logger = null,
    ) {}

    #[Override]
    public function createUser(
        KeycloakUserInterface $localUser,
        PasswordDto $passwordDto,
    ): KeycloakUser {
        $plainPassword = $passwordDto->getPlainPassword();

        if ($plainPassword === null) {
            $credentials = [
                new KeycloakCredential(
                    type: KeycloakCredentialType::password(),
                    credentialData: $this->buildCredentialData(passwordDto: $passwordDto),
                    secretData: $this->buildSecretData(passwordDto: $passwordDto),
                ),
            ];
        } else {
            $credentials = [];
        }

        [$realm, $createdUser] = $this->create(localUser: $localUser, credentials: $credentials, requiredActions: []);

        if ($plainPassword !== null) {
            $resetUserPasswordDto = new ResetUserPasswordDto(
                realm: $realm,
                user: $createdUser,
                type: KeycloakCredentialType::password(),
                value: $plainPassword,
                temporary: false,
            );

            $this->httpClient->resetPassword(dto: $resetUserPasswordDto);
        }

        return $createdUser;
    }

    #[Override]
    public function createUserWithoutPassword(
        KeycloakUserInterface $localUser,
        ?array $requiredActions = null,
    ): KeycloakUser {
        return $this->create(
            localUser: $localUser,
            credentials: [],
            requiredActions: $requiredActions ?? [KeycloakRequiredAction::updatePassword()],
        )[1];
    }

    /**
     * @param list<KeycloakCredential> $credentials
     * @param list<KeycloakRequiredAction> $requiredActions
     *
     * @return array{string, KeycloakUser} the realm and the created user
     */
    private function create(KeycloakUserInterface $localUser, array $credentials, array $requiredActions): array
    {
        $mapper = $this->mapperResolver->resolveForUser(localUser: $localUser);
        $realm = $mapper->getRealm(localUser: $localUser);

        $profileDto = $mapper->prepareLocalUserForKeycloakUserCreation(
            localUser: $localUser,
        );

        $this->assertMappedRealmMatches(
            expectedRealm: $realm,
            mappedRealm: $profileDto->getRealm(),
            operation: 'createUser',
        );

        $createdId = $this->httpClient->createUser(
            dto: new CreateUserDto(
                profile: $profileDto,
                credentials: $credentials,
                requiredActions: $requiredActions,
            ),
        );

        // Keycloak names the new user in the Location header. The email search is only for a server that does not:
        // it fails for a user without an email, or with an email another user shares.
        $createdUser = $createdId !== null
            ? $this->findUserById(realm: $realm, userId: $createdId)
            : $this->findSingleUserByEmail(
                realm: $realm,
                email: $profileDto->getEmail(),
                operation: 'createUser',
            );

        return [$realm, $createdUser];
    }

    /**
     * `SearchUsersDto` is treated here as a query object rather than a raw transport payload.
     *
     * @return list<KeycloakUser>
     */
    #[Override]
    public function searchUsers(SearchUsersDto $dto): array
    {
        return $this->httpClient->getUsers(dto: $dto);
    }

    #[Override]
    public function findUser(KeycloakUserInterface $localUser): KeycloakUser
    {
        $mapper = $this->mapperResolver->resolveForUser(localUser: $localUser);
        $realm = $mapper->getRealm(localUser: $localUser);
        $resolvedUserId = $this->userLookup->resolveUserId(
            realm: $realm,
            keycloakId: $localUser->getKeycloakId(),
            localUserIdAttribute: $mapper->getLocalUserIdAttribute(localUser: $localUser),
            operation: 'findUser',
        );

        return $this->findUserById(
            realm: $realm,
            userId: $resolvedUserId,
        );
    }

    #[Override]
    public function updateUser(
        KeycloakUserInterface $oldUserVersion,
        KeycloakUserInterface $newUserVersion,
    ): KeycloakUser {
        $this->assertLocalUserIdsMatch(
            oldUserVersion: $oldUserVersion,
            newUserVersion: $newUserVersion,
            operation: 'updateUser',
        );
        $this->assertKnownKeycloakUserIdsMatch(
            oldUserVersion: $oldUserVersion,
            newUserVersion: $newUserVersion,
            operation: 'updateUser',
        );

        $mapper = $this->mapperResolver->resolveForUserPair(
            oldUserVersion: $oldUserVersion,
            newUserVersion: $newUserVersion,
        );
        $oldRealm = $mapper->getRealm(localUser: $oldUserVersion);
        $newRealm = $mapper->getRealm(localUser: $newUserVersion);
        if ($oldRealm !== $newRealm) {
            $this->debug(
                message: 'Update user failed: old and new user versions are mapped to different realms.',
                context: [
                    'old_keycloak_user_id' => $oldUserVersion->getKeycloakId(),
                    'new_keycloak_user_id' => $newUserVersion->getKeycloakId(),
                    'old_realm' => $oldRealm,
                    'new_realm' => $newRealm,
                ],
            );

            throw new LogicException('Old and new user versions must reference the same realm.');
        }

        $lookupUser = $this->selectLookupUserForUpdate(
            oldUserVersion: $oldUserVersion,
            newUserVersion: $newUserVersion,
        );
        $localUserIdAttribute = $mapper->getLocalUserIdAttribute(localUser: $lookupUser);
        $resolvedUserId = $this->userLookup->resolveUserId(
            realm: $oldRealm,
            keycloakId: $lookupUser->getKeycloakId(),
            localUserIdAttribute: $localUserIdAttribute,
            operation: 'updateUser',
        );

        $dto = $mapper->prepareLocalUserDiffForKeycloakUserUpdate(
            oldUserVersion: $oldUserVersion,
            newUserVersion: $newUserVersion,
        );

        $this->assertMappedRealmMatches(
            expectedRealm: $oldRealm,
            mappedRealm: $dto->getRealm(),
            operation: 'updateUser',
        );
        $this->assertMappedLocalUserIdMatches(
            expectedLocalUserId: $newUserVersion->getId(),
            mappedLocalUserId: $dto->getLocalUserId(),
            operation: 'updateUser',
        );
        $this->assertOptionalMappedUserIdMatches(
            expectedUserId: $resolvedUserId,
            mappedUserId: $dto->getUserId(),
            operation: 'updateUser',
        );

        $transportDto = new UpdateUserDto(
            realm: $dto->getRealm(),
            profile: $dto->getProfile(),
            userId: $resolvedUserId,
            localUserId: $dto->getLocalUserId(),
        );

        $this->httpClient->updateUser(dto: $transportDto);

        return $this->findUserById(
            realm: $oldRealm,
            userId: $resolvedUserId,
        );
    }

    #[Override]
    public function findUsersByLocalId(KeycloakUserInterface $localUser): array
    {
        $mapper = $this->mapperResolver->resolveForUser(localUser: $localUser);

        return $this->userLookup->findByLocalId(
            realm: $mapper->getRealm(localUser: $localUser),
            localUserIdAttribute: $mapper->getLocalUserIdAttribute(localUser: $localUser),
        );
    }

    #[Override]
    public function deleteUser(KeycloakUserInterface $user): void
    {
        $mapper = $this->mapperResolver->resolveForUser(localUser: $user);
        $realm = $mapper->getRealm(localUser: $user);
        $resolvedUserId = $this->userLookup->resolveUserId(
            realm: $realm,
            keycloakId: $user->getKeycloakId(),
            localUserIdAttribute: $mapper->getLocalUserIdAttribute(localUser: $user),
            operation: 'deleteUser',
        );
        $deleteDto = $mapper->prepareLocalUserForKeycloakUserDeletion(localUser: $user);

        $this->assertMappedRealmMatches(
            expectedRealm: $realm,
            mappedRealm: $deleteDto->getRealm(),
            operation: 'deleteUser',
        );
        $this->assertMappedLocalUserIdMatches(
            expectedLocalUserId: $user->getId(),
            mappedLocalUserId: $deleteDto->getLocalUserId(),
            operation: 'deleteUser',
        );
        $this->assertOptionalMappedUserIdMatches(
            expectedUserId: $resolvedUserId,
            mappedUserId: $deleteDto->getUserId(),
            operation: 'deleteUser',
        );

        $this->httpClient->deleteUser(
            new DeleteUserDto(
                realm: $deleteDto->getRealm(),
                userId: $resolvedUserId,
                localUserId: $deleteDto->getLocalUserId(),
            ),
        );
    }

    #[Override]
    public function findUserById(string $realm, UuidInterface $userId): KeycloakUser
    {
        try {
            return $this->httpClient->getUserById(
                dto: new GetUserByIdDto(
                    realm: $realm,
                    userId: $userId,
                ),
            );
        } catch (LogicException $exception) {
            $this->debug(
                message: 'User lookup failed: user was not found by identifier.',
                context: [
                    'realm' => $realm,
                    'expected_user_id' => $userId->toString(),
                ],
            );

            throw $exception;
        } catch (\Throwable $exception) {
            $this->debug(
                message: 'User lookup failed: user request by identifier returned an error.',
                context: [
                    'realm' => $realm,
                    'expected_user_id' => $userId->toString(),
                    'exception_class' => $exception::class,
                    'exception_message' => $exception->getMessage(),
                ],
            );

            throw $exception;
        }
    }

    private function findSingleUserByEmail(string $realm, string $email, string $operation): KeycloakUser
    {
        $searchDto = new SearchUsersDto(
            realm: $realm,
            email: $email,
            exact: true,
        );

        $users = $this->searchUsers(dto: $searchDto);

        if (count($users) === 1) {
            return $users[0];
        }

        $this->debug(
            message: 'User lookup failed: user email search did not return exactly one result.',
            context: [
                'realm' => $realm,
                'operation' => $operation,
                'email' => $email,
                'found_user_ids' => array_values(array_map(
                    static fn(KeycloakUser $user): string => $user->getKeycloakId(),
                    $users,
                )),
            ],
        );

        throw new LogicException(
            message: sprintf(
                'Expected exactly one user with email "%s" in realm "%s" during %s, got %d.',
                $email,
                $realm,
                $operation,
                count($users),
            ),
        );
    }

    private function assertMappedRealmMatches(string $expectedRealm, string $mappedRealm, string $operation): void
    {
        if ($expectedRealm === $mappedRealm) {
            return;
        }

        $this->debug(
            message: 'Mapper returned realm different from mapper::getRealm().',
            context: [
                'operation' => $operation,
                'expected_realm' => $expectedRealm,
                'mapped_realm' => $mappedRealm,
            ],
        );

        throw new LogicException(
            message: sprintf(
                'Mapper realm mismatch during %s. Expected "%s", got "%s".',
                $operation,
                $expectedRealm,
                $mappedRealm,
            ),
        );
    }

    private function assertOptionalMappedUserIdMatches(
        UuidInterface $expectedUserId,
        ?UuidInterface $mappedUserId,
        string $operation,
    ): void {
        if ($mappedUserId === null) {
            return;
        }

        if ($expectedUserId->equals($mappedUserId)) {
            return;
        }

        $this->debug(
            message: 'Mapper returned Keycloak user id different from local user identifier.',
            context: [
                'operation' => $operation,
                'expected_keycloak_user_id' => $expectedUserId->toString(),
                'mapped_keycloak_user_id' => $mappedUserId->toString(),
            ],
        );

        throw new LogicException(
            message: sprintf(
                'Mapper Keycloak user id mismatch during %s. Expected "%s", got "%s".',
                $operation,
                $expectedUserId->toString(),
                $mappedUserId->toString(),
            ),
        );
    }

    private function selectLookupUserForUpdate(
        KeycloakUserInterface $oldUserVersion,
        KeycloakUserInterface $newUserVersion,
    ): KeycloakUserInterface {
        if ($newUserVersion->getKeycloakId() !== null || $oldUserVersion->getKeycloakId() === null) {
            return $newUserVersion;
        }

        return $oldUserVersion;
    }

    private function assertLocalUserIdsMatch(
        KeycloakUserInterface $oldUserVersion,
        KeycloakUserInterface $newUserVersion,
        string $operation,
    ): void {
        $oldLocalUserId = LocalUserIdentifier::normalize($oldUserVersion->getId());
        $newLocalUserId = LocalUserIdentifier::normalize($newUserVersion->getId());

        if ($oldLocalUserId === $newLocalUserId) {
            return;
        }

        $this->debug(
            message: 'Update user failed: old and new local user identifiers are different.',
            context: [
                'operation' => $operation,
                'old_local_user_id' => LocalUserIdentifier::logValue($oldUserVersion->getId()),
                'new_local_user_id' => LocalUserIdentifier::logValue($newUserVersion->getId()),
            ],
        );

        throw new LogicException('Old and new user versions must reference the same local user id.');
    }

    private function assertKnownKeycloakUserIdsMatch(
        KeycloakUserInterface $oldUserVersion,
        KeycloakUserInterface $newUserVersion,
        string $operation,
    ): void {
        $oldKeycloakId = $oldUserVersion->getKeycloakId();
        $newKeycloakId = $newUserVersion->getKeycloakId();
        if ($oldKeycloakId === null || $newKeycloakId === null || $oldKeycloakId === $newKeycloakId) {
            return;
        }

        $this->debug(
            message: 'Update user failed: old and new Keycloak user identifiers are different.',
            context: [
                'operation' => $operation,
                'old_local_user_id' => LocalUserIdentifier::logValue($oldUserVersion->getId()),
                'new_local_user_id' => LocalUserIdentifier::logValue($newUserVersion->getId()),
                'old_keycloak_user_id' => $oldKeycloakId,
                'new_keycloak_user_id' => $newKeycloakId,
            ],
        );

        throw new LogicException('Old and new user versions must reference the same Keycloak user id.');
    }

    private function assertMappedLocalUserIdMatches(
        int|string|UuidInterface $expectedLocalUserId,
        int|string|UuidInterface|null $mappedLocalUserId,
        string $operation,
    ): void {
        if ($mappedLocalUserId === null) {
            $this->debug(
                message: 'Mapper did not provide local user id metadata.',
                context: [
                    'operation' => $operation,
                    'expected_local_user_id' => LocalUserIdentifier::logValue($expectedLocalUserId),
                ],
            );

            throw new LogicException(
                message: sprintf('Mapper local user id is missing during %s.', $operation),
            );
        }

        $expected = LocalUserIdentifier::normalize($expectedLocalUserId);
        $mapped = LocalUserIdentifier::normalize($mappedLocalUserId);

        if ($expected === $mapped) {
            return;
        }

        $this->debug(
            message: 'Mapper returned local user id different from local user identifier.',
            context: [
                'operation' => $operation,
                'expected_local_user_id' => LocalUserIdentifier::logValue($expectedLocalUserId),
                'mapped_local_user_id' => LocalUserIdentifier::logValue($mappedLocalUserId),
            ],
        );

        throw new LogicException(
            message: sprintf(
                'Mapper local user id mismatch during %s. Expected "%s", got "%s".',
                $operation,
                $expected,
                $mapped,
            ),
        );
    }

    /**
     * Keycloak's credentialData: the algorithm id, informational iterations, and the parameters the hash string does
     * not carry (`additionalParameters`, a list of strings per key, as Keycloak stores it).
     */
    private function buildCredentialData(PasswordDto $passwordDto): string
    {
        $hashAlgorithm = $passwordDto->getHashAlgorithm();
        if ($hashAlgorithm === null) {
            throw new LogicException('Hash algorithm is required to build credentials data');
        }

        $credentialData = [
            'algorithm' => $hashAlgorithm->value,
            'hashIterations' => $passwordDto->getHashIterations() ?? 1,
        ];
        if ($passwordDto->getHashParameters() !== []) {
            $credentialData['additionalParameters'] = array_map(
                static fn(string|int $value): array => [(string) $value],
                $passwordDto->getHashParameters(),
            );
        }

        return json_encode(value: $credentialData, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * Keycloak's secretData: the hash and, when there is one, the salt. Keycloak reads `salt` as base64.
     */
    private function buildSecretData(PasswordDto $passwordDto): string
    {
        $secretData = ['value' => $this->requireHashedPassword(passwordDto: $passwordDto)];
        $salt = $passwordDto->getHashSalt();
        if ($salt !== null && $salt !== '') {
            $secretData['salt'] = base64_encode($salt);
        }

        return json_encode(value: $secretData, flags: JSON_THROW_ON_ERROR);
    }

    private function requireHashedPassword(PasswordDto $passwordDto): string
    {
        $hashedPassword = $passwordDto->getHashedPassword();
        if ($hashedPassword === null) {
            throw new LogicException('Hashed password is required to build credentials data');
        }

        return $hashedPassword;
    }

    /**
     * @param array<string, mixed> $context
     */
    private function debug(string $message, array $context = []): void
    {
        $this->logger?->debug(message: $message, context: $context);
    }
}
