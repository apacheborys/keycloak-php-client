<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Tests\E2E;

use Apacheborys\KeycloakPhpClient\DTO\PasswordDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\ClientScope\DeleteClientScopeProtocolMapperDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Oidc\OidcTokenRequestDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\DeleteUserProfileAttributeDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\EnsureUserIdentifierAttributeDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\GetUserProfileDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Role\DeleteRoleDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\DeleteUserDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\GetUserCredentialsDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\SearchUsersDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\SetUserPasswordDto;
use Apacheborys\KeycloakPhpClient\Entity\KeycloakUserCredential;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakAuthenticationException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakNotFoundException;
use Apacheborys\KeycloakPhpClient\Http\KeycloakHttpClientInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakServiceInterface;
use Apacheborys\KeycloakPhpClient\Tests\E2E\Support\E2ESettings;
use Apacheborys\KeycloakPhpClient\Tests\E2E\Support\E2ETestCase;
use Apacheborys\KeycloakPhpClient\Tests\E2E\Support\E2EUserMapper;
use Apacheborys\KeycloakPhpClient\Tests\Service\Fixtures\ServiceTestUser;
use Apacheborys\KeycloakPhpClient\ValueObject\KeycloakRequiredAction;
use Apacheborys\KeycloakPhpClient\ValueObject\OidcGrantType;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\Group;
use Ramsey\Uuid\UuidInterface;

/**
 * Drives one user through the full lifecycle via the service facade, exactly as an application would:
 * identifier-attribute bootstrap -> create (with role sync) -> lookup -> login/JWT -> update -> delete,
 * plus importing a user with an already-hashed (bcrypt) password, as done when migrating users into Keycloak.
 *
 * Every Keycloak object is created with a per-run name and removed in tearDownAfterClass(),
 * including the user-profile attribute and the protocol mapper added to the realm "profile" scope.
 */
#[Group('e2e')]
final class UserLifecycleE2ETest extends E2ETestCase
{
    private const string CLIENT_SCOPE = 'profile';

    private static KeycloakHttpClientInterface $httpClient;
    private static KeycloakServiceInterface $service;
    private static string $attributeName;
    private static string $claimName;
    private static string $password;
    private static ?UuidInterface $createdUserId = null;
    private static ?UuidInterface $importedUserId = null;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::$httpClient = self::createHttpClient();
        self::$attributeName = self::resourceName('external-id');
        self::$claimName = 'e2e_external_id_' . self::$runId;
        self::$password = 'E2e-' . self::$runId . '-Pa55word!';
        self::$service = self::createService(
            httpClient: self::$httpClient,
            mappers: [
                new E2EUserMapper(
                    config: self::$config,
                    localUserIdAttributeName: self::$attributeName,
                    // The realm may already require application attributes of its own.
                    requiredRealmAttributes: self::requiredRealmAttributeValues(
                        httpClient: self::$httpClient,
                        managedAttributeNames: [self::$attributeName],
                    ),
                ),
            ],
        );
    }

    public static function tearDownAfterClass(): void
    {
        if (!isset(self::$httpClient)) {
            return; // skipped: nothing was created
        }

        $realm = self::$config->realm;

        foreach ([self::$createdUserId, self::$importedUserId] as $userId) {
            if ($userId === null) {
                continue;
            }

            self::cleanup(static function () use ($realm, $userId): void {
                try {
                    self::$httpClient->deleteUser(new DeleteUserDto(realm: $realm, userId: $userId));
                } catch (KeycloakNotFoundException) {
                    // already deleted by the test itself
                }
            });
        }

        foreach (['reader', 'writer'] as $role) {
            self::cleanup(static function () use ($realm, $role): void {
                try {
                    self::$httpClient->deleteRole(
                        new DeleteRoleDto(realm: $realm, roleName: self::resourceName($role)),
                    );
                } catch (KeycloakNotFoundException) {
                    // role was never created
                }
            });
        }

        self::cleanup(static function () use ($realm): void {
            $scopeId = self::clientScopeId(self::$httpClient, self::CLIENT_SCOPE);
            foreach (self::attributeMappers(self::$httpClient, self::CLIENT_SCOPE, self::$attributeName) as $mapper) {
                $mapperId = $mapper->getId();
                if ($mapperId instanceof UuidInterface) {
                    self::$httpClient->deleteClientScopeProtocolMapper(
                        new DeleteClientScopeProtocolMapperDto(
                            realm: $realm,
                            clientScopeId: $scopeId,
                            protocolMapperId: $mapperId,
                        ),
                    );
                }
            }
        });

        self::cleanup(static function () use ($realm): void {
            $profile = self::$httpClient->getUserProfile(new GetUserProfileDto(realm: $realm));
            if ($profile->hasAttribute(self::$attributeName)) {
                self::$httpClient->deleteUserProfileAttribute(
                    new DeleteUserProfileAttributeDto(realm: $realm, attributeName: self::$attributeName),
                );
            }
        });
    }

    public function testIdentifierAttributeIsDeclaredAndExposedInJwt(): void
    {
        $ensure = new EnsureUserIdentifierAttributeDto(
            attributeName: self::$attributeName,
            displayName: 'E2E external id ' . self::$runId,
            createIfMissing: true,
            exposeInJwt: true,
            clientScopeName: self::CLIENT_SCOPE,
            jwtClaimName: self::$claimName,
        );

        self::$service->ensureUserIdentifierAttribute(realm: self::$config->realm, dto: $ensure);
        // Second call must be a no-op update, not a duplicate attribute or mapper.
        self::$service->ensureUserIdentifierAttribute(realm: self::$config->realm, dto: $ensure);

        $profile = self::$httpClient->getUserProfile(new GetUserProfileDto(realm: self::$config->realm));
        self::assertTrue($profile->hasAttribute(self::$attributeName));

        $mappers = self::attributeMappers(self::$httpClient, self::CLIENT_SCOPE, self::$attributeName);
        self::assertCount(1, $mappers);
        self::assertSame(self::$claimName, $mappers[0]->getConfigAsArray()['claim.name'] ?? null);
    }

    #[Depends('testIdentifierAttributeIsDeclaredAndExposedInJwt')]
    public function testCreateUserStoresIdentifierAndSynchronizesRoles(): void
    {
        $created = self::$service->createUser(self::localUser(), new PasswordDto(plainPassword: self::$password));
        self::$createdUserId = $created->getId();

        self::assertSame(self::resourceName('alice'), $created->getUsername());
        self::assertSame([self::localId()], $created->getAttributes()[self::$attributeName] ?? null);
    }

    #[Depends('testCreateUserStoresIdentifierAndSynchronizesRoles')]
    public function testUserIsFoundByLocalIdentifierAndByEmail(): void
    {
        // No Keycloak id on the local user: the service must resolve it through the identifier attribute.
        $found = self::$service->findUser(self::localUser());
        self::assertTrue($found->getId()->equals(self::$createdUserId));

        $matches = self::$service->searchUsers(
            new SearchUsersDto(realm: self::$config->realm, email: self::email(), exact: true),
        );
        self::assertCount(1, $matches);
        self::assertTrue($matches[0]->getId()->equals(self::$createdUserId));
    }

    #[Depends('testCreateUserStoresIdentifierAndSynchronizesRoles')]
    public function testLoginIssuesVerifiableTokenWithRolesAndIdentifierClaim(): void
    {
        $tokens = self::$service->loginUser(self::localUser(), self::$password);
        $payload = $tokens->getAccessToken()->getPayload();

        self::assertTrue($payload->getSub()->equals(self::requireUserId()));
        self::assertContains(self::resourceName('reader'), $payload->getRealmAccess()['roles']);
        self::assertSame(self::localId(), $payload->getClaim(self::$claimName));
        self::assertTrue(self::$service->verifyJwt(
            $tokens->getAccessToken()->getRawToken(),
            [self::$config->baseUrl . '/realms/' . self::$config->realm],
            ['account'],
        ));

        $refreshToken = $tokens->getRefreshToken();
        self::assertNotNull($refreshToken);

        $refreshed = self::$service->refreshToken(
            new OidcTokenRequestDto(
                realm: self::$config->realm,
                clientId: self::$config->clientId,
                clientSecret: self::$config->clientSecret,
                refreshToken: $refreshToken,
                grantType: OidcGrantType::REFRESH_TOKEN,
            ),
        );
        self::assertTrue($payload->getSub()->equals($refreshed->getAccessToken()->getPayload()->getSub()));
    }

    #[Depends('testCreateUserStoresIdentifierAndSynchronizesRoles')]
    public function testLoginWithWrongPasswordIsAuthenticationFailure(): void
    {
        $this->expectException(KeycloakAuthenticationException::class);

        self::$service->loginUser(self::localUser(), 'wrong-' . self::$password);
    }

    #[Depends('testCreateUserStoresIdentifierAndSynchronizesRoles')]
    public function testUpdateUserChangesProfileAndReplacesRoles(): void
    {
        $before = self::localUser(keycloakId: self::$createdUserId?->toString());
        $after = self::localUser(
            keycloakId: self::$createdUserId?->toString(),
            firstName: 'Alicia',
            roles: [self::resourceName('writer')],
        );

        self::$service->updateUser($before, $after);

        $reloaded = self::$service->findUserById(self::$config->realm, self::requireUserId());
        self::assertSame('Alicia', $reloaded->getFirstName());
        self::assertSame([self::localId()], $reloaded->getAttributes()[self::$attributeName] ?? null);

        $payload = self::$service->loginUser($after, self::$password)->getAccessToken()->getPayload();
        $roles = $payload->getRealmAccess()['roles'];
        self::assertContains(self::resourceName('writer'), $roles);
        self::assertNotContains(self::resourceName('reader'), $roles);
    }

    #[Depends('testCreateUserStoresIdentifierAndSynchronizesRoles')]
    public function testDeleteUserRemovesItFromKeycloak(): void
    {
        self::$service->deleteUser(self::localUser(keycloakId: self::$createdUserId?->toString()));

        $this->expectException(KeycloakNotFoundException::class);
        self::$service->findUserById(self::$config->realm, self::requireUserId());
    }

    #[Depends('testIdentifierAttributeIsDeclaredAndExposedInJwt')]
    public function testImportedUserWithBcryptHashCanLogInWithOriginalPassword(): void
    {
        $plainPassword = 'Imported-' . self::$runId . '-Secret!';

        // Same shape as a migration payload: the application only knows the hash, never the password.
        $this->assertImportedHashLogsIn(
            'bcrypt',
            PasswordDto::fromPhpHash(password_hash($plainPassword, PASSWORD_BCRYPT, ['cost' => 4])),
            $plainPassword,
        );
    }

    /**
     * Symfony's MessageDigestPasswordHasher with a per-user salt: the salt reaches Keycloak base64-encoded, as Keycloak
     * decodes it (keycloak-cluster TDD-003 §4.6). Before 0.5 the client sent it raw, and such a user could not log in.
     */
    #[Depends('testIdentifierAttributeIsDeclaredAndExposedInJwt')]
    public function testImportedUserWithSaltedMessageDigestCanLogInWithOriginalPassword(): void
    {
        $plainPassword = 'Digest-' . self::$runId . '-Secret!';
        $salt = 'salt-' . self::$runId;

        // MessageDigestPasswordHasher::hash() with its defaults: sha512, 5000 iterations, base64.
        $salted = $plainPassword . '{' . $salt . '}';
        $digest = hash('sha512', $salted, true);
        for ($i = 1; $i < 5000; ++$i) {
            $digest = hash('sha512', $digest . $salted, true);
        }

        $this->assertImportedHashLogsIn(
            'digest',
            PasswordDto::symfonyMessageDigest(base64_encode($digest), $salt),
            $plainPassword,
        );
    }

    /**
     * A user whose hash cannot be exported is created without a password and must set one (TDD-010 §4.3); the app's
     * forward of a password changed later sets it by id (§4.4).
     */
    #[Depends('testIdentifierAttributeIsDeclaredAndExposedInJwt')]
    public function testUserCreatedWithoutPasswordMustSetOneUntilItIsSet(): void
    {
        $user = new ServiceTestUser(
            keycloakId: null,
            username: self::resourceName('no-password'),
            email: self::resourceName('no-password') . '@example.test',
            firstName: 'No',
            lastName: 'Password',
            roles: [],
            id: 'no-password-' . self::$runId,
        );

        $created = self::$service->createUserWithoutPassword($user);
        self::$importedUserId = $created->getId();
        $plainPassword = 'Forwarded-' . self::$runId . '-Secret!';

        try {
            $actions = array_map(
                static fn(KeycloakRequiredAction $action): string => $action->value(),
                $created->getRequiredActions(),
            );
            self::assertContains(KeycloakRequiredAction::UPDATE_PASSWORD, $actions);
            self::assertSame([], self::passwordAlgorithms($created->getId()));
            $byLocalId = self::$service->findUsersByLocalId($user);
            self::assertCount(1, $byLocalId, 'the local id attribute finds the user it was created with');
            self::assertTrue($byLocalId[0]->getId()->equals($created->getId()));

            self::$httpClient->setPassword(new SetUserPasswordDto(
                realm: self::$config->realm,
                userId: $created->getId(),
                password: $plainPassword,
            ));

            self::assertCount(1, self::passwordAlgorithms($created->getId()));
            $tokens = self::$service->loginUser($user, $plainPassword);
            self::assertTrue($tokens->getAccessToken()->getPayload()->getSub()->equals($created->getId()));
        } finally {
            self::$httpClient->deleteUser(new DeleteUserDto(realm: self::$config->realm, userId: $created->getId()));
        }
    }

    /**
     * @return list<string> the algorithm of each of the user's password credentials
     */
    private static function passwordAlgorithms(UuidInterface $userId): array
    {
        $credentials = self::$httpClient->getUserCredentials(
            new GetUserCredentialsDto(realm: self::$config->realm, userId: $userId),
        );

        $passwords = array_filter(
            $credentials,
            static fn(KeycloakUserCredential $credential): bool => $credential->isPassword(),
        );

        return array_values(array_map(
            static fn(KeycloakUserCredential $credential): string => $credential->getAlgorithm() ?? '?',
            $passwords,
        ));
    }

    private function assertImportedHashLogsIn(string $name, PasswordDto $password, string $plainPassword): void
    {
        $providerId = $password->getHashAlgorithm()->value ?? '';
        if (!self::$config->supportsPasswordHashing($providerId)) {
            self::markTestSkipped(sprintf(
                'No "%s" password-hashing provider known for this Keycloak (not part of stock Keycloak; it comes from '
                . 'keycloak-legacy-hash). Known providers: [%s]. If the server has it, set %s=%s.',
                $providerId,
                implode(', ', self::$config->passwordHashingProviders),
                E2ESettings::ENV_PASSWORD_HASHING_PROVIDERS,
                $providerId,
            ));
        }

        $importedUser = new ServiceTestUser(
            keycloakId: null,
            username: self::resourceName('imported-' . $name),
            email: self::resourceName('imported-' . $name) . '@example.test',
            firstName: 'Imported',
            lastName: 'E2E',
            roles: [], // no role sync for this user
            id: 'imported-' . $name . '-' . self::$runId,
        );

        $created = self::$service->createUser($importedUser, $password);
        self::$importedUserId = $created->getId();

        try {
            // The legacy-credential report reads this (keycloak-cluster TDD-010 §4.5): the imported hash's id...
            self::assertSame([$providerId], self::passwordAlgorithms($created->getId()));

            $tokens = self::$service->loginUser($importedUser, $plainPassword);
            self::assertTrue($tokens->getAccessToken()->getPayload()->getSub()->equals($created->getId()));
            // ...and after the first login, Keycloak's own hash.
            self::assertNotSame([$providerId], self::passwordAlgorithms($created->getId()));

            try {
                self::$service->loginUser($importedUser, 'wrong-' . $plainPassword);
                self::fail('Login with a wrong password must be rejected for an imported user.');
            } catch (KeycloakAuthenticationException) {
                // expected
            }
        } finally {
            self::$service->deleteUser(
                new ServiceTestUser(
                    keycloakId: $created->getKeycloakId(),
                    username: $importedUser->getUsername(),
                    email: $importedUser->getEmail(),
                    id: $importedUser->getId(),
                ),
            );
        }
    }

    /**
     * @param list<string>|null $roles
     */
    private static function localUser(
        ?string $keycloakId = null,
        string $firstName = 'Alice',
        ?array $roles = null,
    ): ServiceTestUser {
        return new ServiceTestUser(
            keycloakId: $keycloakId,
            username: self::resourceName('alice'),
            email: self::email(),
            emailVerified: true,
            firstName: $firstName,
            lastName: 'E2E',
            enabled: true,
            roles: $roles ?? [self::resourceName('reader')],
            id: self::localId(),
        );
    }

    private static function localId(): string
    {
        return 'local-' . self::$runId;
    }

    private static function email(): string
    {
        return self::resourceName('alice') . '@example.test';
    }

    private static function requireUserId(): UuidInterface
    {
        return self::$createdUserId ?? throw new \LogicException('User was not created.');
    }
}
