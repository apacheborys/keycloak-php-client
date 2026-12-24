<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Tests\E2E;

use Apacheborys\KeycloakPhpClient\DTO\PasswordDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\ClientScope\DeleteClientScopeProtocolMapperDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\ClientScope\GetClientScopeProtocolMappersDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\ClientScope\GetClientScopesDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\DeleteUserProfileAttributeDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\EnsureUserIdentifierAttributeDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\GetUserProfileDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\UpdateUserProfileAttributeDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\DeleteUserDto;
use Apacheborys\KeycloakPhpClient\DTO\Response\Realm\ClientScopeDto;
use Apacheborys\KeycloakPhpClient\DTO\Response\Realm\ClientScopesProtocolMapperDto;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakNotFoundException;
use Apacheborys\KeycloakPhpClient\Http\KeycloakHttpClientInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakServiceInterface;
use Apacheborys\KeycloakPhpClient\Tests\E2E\Support\E2ETestCase;
use Apacheborys\KeycloakPhpClient\Tests\E2E\Support\E2EUserMapper;
use Apacheborys\KeycloakPhpClient\Tests\Service\Fixtures\ServiceTestUser;
use Apacheborys\KeycloakPhpClient\Tests\Support\Http\NativePsr18Client;
use Apacheborys\KeycloakPhpClient\Tests\Support\Http\SimpleRequestFactory;
use Apacheborys\KeycloakPhpClient\Tests\Support\Http\SimpleStreamFactory;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\Group;
use Ramsey\Uuid\UuidInterface;

/**
 * The identifier attribute decides which local user a token belongs to, so only administrators may
 * change it. This test asks Keycloak itself: a user tries to rewrite the attribute through the
 * Account API, first on an attribute with the permissions older releases created (the attempt must
 * succeed, proving the test can see the problem), then after ensureUserIdentifierAttribute() has
 * reconciled the permissions (the attempt must change nothing, neither the stored value nor the claim).
 */
#[Group('e2e')]
final class IdentifierAttributePermissionsE2ETest extends E2ETestCase
{
    private const string CLIENT_SCOPE = 'profile';

    private static KeycloakHttpClientInterface $httpClient;
    private static KeycloakServiceInterface $service;
    private static string $attributeName;
    private static string $claimName;
    private static string $password;
    private static ?UuidInterface $userId = null;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::$httpClient = self::createHttpClient();
        self::$attributeName = self::resourceName('local-id');
        self::$claimName = 'e2e_local_id_' . self::$runId;
        self::$password = 'E2e-' . self::$runId . '-Pa55word!';
        self::$service = self::createService(
            httpClient: self::$httpClient,
            mappers: [
                new E2EUserMapper(
                    config: self::$config,
                    localUserIdAttributeName: self::$attributeName,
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
        $userId = self::$userId;

        if ($userId !== null) {
            self::cleanup(static function () use ($realm, $userId): void {
                try {
                    self::$httpClient->deleteUser(new DeleteUserDto(realm: $realm, userId: $userId));
                } catch (KeycloakNotFoundException) {
                    // already gone
                }
            });
        }

        self::cleanup(static function () use ($realm): void {
            $scopeId = self::profileScopeId();
            foreach (self::identifierMappers() as $mapper) {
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

    public function testNewIdentifierAttributeIsEditableByAdministratorsOnly(): void
    {
        self::$service->ensureUserIdentifierAttribute(realm: self::$config->realm, dto: self::ensureDto());

        self::assertSame(['admin'], self::attributeEditors());
    }

    #[Depends('testNewIdentifierAttributeIsEditableByAdministratorsOnly')]
    public function testUserCanRewriteTheAttributeWhileUsersMayEditIt(): void
    {
        self::makeAttributeUserEditable();
        $created = self::$service->createUser(self::localUser(), new PasswordDto(plainPassword: self::$password));
        self::$userId = $created->getId();

        $status = self::rewriteOwnAttribute('someone-else-' . self::$runId);

        self::assertSame(204, $status, 'Precondition: Keycloak lets a user edit an attribute that grants "user" edit.');
        self::assertSame(['someone-else-' . self::$runId], self::storedAttributeValue());

        // Restore the original value as an administrator for the next step.
        self::$service->updateUser(self::localUser(keycloakId: self::$userId?->toString()), self::localUser(
            keycloakId: self::$userId?->toString(),
        ));
        self::assertSame([self::localId()], self::storedAttributeValue());
    }

    #[Depends('testUserCanRewriteTheAttributeWhileUsersMayEditIt')]
    public function testEnsureTakesEditAwayFromUsersAndTheRewriteNoLongerWorks(): void
    {
        self::$service->ensureUserIdentifierAttribute(realm: self::$config->realm, dto: self::ensureDto());
        self::assertSame(['admin'], self::attributeEditors());

        $status = self::rewriteOwnAttribute('someone-else-' . self::$runId);

        // Keycloak either rejects the request or ignores the read-only attribute; both are fine.
        self::assertContains($status, [204, 400]);
        self::assertSame([self::localId()], self::storedAttributeValue());

        $claim = self::$service->loginUser(self::localUser(), self::$password)
            ->getAccessToken()
            ->getPayload()
            ->getClaim(self::$claimName);
        self::assertSame(self::localId(), $claim);
    }

    private static function ensureDto(): EnsureUserIdentifierAttributeDto
    {
        return new EnsureUserIdentifierAttributeDto(
            attributeName: self::$attributeName,
            displayName: 'E2E local id ' . self::$runId,
            createIfMissing: true,
            exposeInJwt: true,
            clientScopeName: self::CLIENT_SCOPE,
            jwtClaimName: self::$claimName,
        );
    }

    /**
     * Puts the attribute into the state older releases created: users may edit it.
     */
    private static function makeAttributeUserEditable(): void
    {
        $attribute = self::$httpClient
            ->getUserProfile(new GetUserProfileDto(realm: self::$config->realm))
            ->getAttribute(self::$attributeName)
            ?? throw new \LogicException('Identifier attribute is missing.');

        self::$httpClient->updateUserProfileAttribute(new UpdateUserProfileAttributeDto(
            realm: self::$config->realm,
            attribute: $attribute->withPermissions([
                'view' => $attribute->getPermissions()['view'],
                'edit' => ['admin', 'user'],
            ]),
        ));
        self::assertSame(['admin', 'user'], self::attributeEditors());
    }

    /**
     * Sends the request a user's browser would send from the Account Console.
     */
    private static function rewriteOwnAttribute(string $value): int
    {
        $token = self::$service->loginUser(self::localUser(), self::$password)->getAccessToken()->getRawToken();
        $user = self::localUser();
        $body = json_encode([
            'username' => $user->getUsername(),
            'email' => $user->getEmail(),
            'firstName' => $user->getFirstName(),
            'lastName' => $user->getLastName(),
            'attributes' => [self::$attributeName => [$value]],
        ], JSON_THROW_ON_ERROR);

        $request = new SimpleRequestFactory()
            ->createRequest('POST', self::$config->baseUrl . '/realms/' . rawurlencode(self::$config->realm) . '/account/')
            ->withHeader('Authorization', 'Bearer ' . $token)
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Accept', 'application/json')
            ->withBody(new SimpleStreamFactory()->createStream($body));

        return new NativePsr18Client()->sendRequest($request)->getStatusCode();
    }

    /**
     * @return list<string>|null
     */
    private static function storedAttributeValue(): ?array
    {
        $user = self::$service->findUserById(
            self::$config->realm,
            self::$userId ?? throw new \LogicException('User was not created.'),
        );

        return $user->getAttributes()[self::$attributeName] ?? null;
    }

    /**
     * @return list<string>
     */
    private static function attributeEditors(): array
    {
        $attribute = self::$httpClient
            ->getUserProfile(new GetUserProfileDto(realm: self::$config->realm))
            ->getAttribute(self::$attributeName)
            ?? throw new \LogicException('Identifier attribute is missing.');

        return $attribute->getPermissions()['edit'];
    }

    private static function localUser(?string $keycloakId = null): ServiceTestUser
    {
        return new ServiceTestUser(
            keycloakId: $keycloakId,
            username: self::resourceName('bob'),
            email: self::resourceName('bob') . '@example.test',
            emailVerified: true,
            firstName: 'Bob',
            lastName: 'E2E',
            enabled: true,
            roles: [],
            id: self::localId(),
        );
    }

    private static function localId(): string
    {
        return 'local-' . self::$runId;
    }

    private static function profileScopeId(): UuidInterface
    {
        foreach (self::$httpClient->getClientScopes(new GetClientScopesDto(realm: self::$config->realm)) as $scope) {
            /** @var ClientScopeDto $scope */
            if ($scope->getName() === self::CLIENT_SCOPE && $scope->getId() !== null) {
                return $scope->getId();
            }
        }

        throw new \LogicException(sprintf('Client scope "%s" not found in realm.', self::CLIENT_SCOPE));
    }

    /**
     * @return list<ClientScopesProtocolMapperDto>
     */
    private static function identifierMappers(): array
    {
        $mappers = self::$httpClient->getClientScopeProtocolMappers(
            new GetClientScopeProtocolMappersDto(realm: self::$config->realm, clientScopeId: self::profileScopeId()),
        );

        return array_values(array_filter(
            $mappers,
            static fn (ClientScopesProtocolMapperDto $mapper): bool
                => ($mapper->getConfigAsArray()['user.attribute'] ?? null) === self::$attributeName,
        ));
    }
}
