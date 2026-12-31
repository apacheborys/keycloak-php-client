<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Tests\Service;

use Apacheborys\KeycloakPhpClient\DTO\PasswordDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\AttributeDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\UserProfileDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Oidc\OidcTokenRequestDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\EnsureUserIdentifierAttributeDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Role\AssignUserRolesDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Role\CreateRoleDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Role\UserRolesDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\CreateUserDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\CreateUserProfileDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\DeleteUserDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\GetUserByIdDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\SearchUsersDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\UpdateUserDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\UpdateUserProfileDto;
use Apacheborys\KeycloakPhpClient\DTO\Response\Oidc\JwkDto;
use Apacheborys\KeycloakPhpClient\DTO\Response\Oidc\JwksDto;
use Apacheborys\KeycloakPhpClient\DTO\Response\Oidc\OidcTokenResponseDto;
use Apacheborys\KeycloakPhpClient\DTO\Response\Oidc\OpenIdConfigurationDto;
use Apacheborys\KeycloakPhpClient\DTO\RoleDto;
use Apacheborys\KeycloakPhpClient\Entity\JsonWebToken;
use Apacheborys\KeycloakPhpClient\Entity\KeycloakUser;
use Apacheborys\KeycloakPhpClient\Http\Test\TestKeycloakHttpClient;
use Apacheborys\KeycloakPhpClient\Service\KeycloakServiceFactory;
use Apacheborys\KeycloakPhpClient\Service\KeycloakServiceInterface;
use Apacheborys\KeycloakPhpClient\Tests\Service\Fixtures\ServiceTestMapper;
use Apacheborys\KeycloakPhpClient\Tests\Service\Fixtures\ServiceTestUser;
use Apacheborys\KeycloakPhpClient\Tests\Support\JwtTestFactory;
use Apacheborys\KeycloakPhpClient\ValueObject\OidcGrantType;
use LogicException;
use OpenSSLAsymmetricKey;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use RuntimeException;

final class KeycloakServiceTest extends TestCase
{
    public function testCreateUserWithPlainPasswordResetsPasswordAndReturnsUser(): void
    {
        $httpClient = new TestKeycloakHttpClient();

        $profileDto = new CreateUserProfileDto(
            username: 'user@example.com',
            email: 'user@example.com',
            emailVerified: true,
            enabled: true,
            firstName: 'User',
            lastName: 'Example',
            realm: 'master',
        );

        $loginDto = new OidcTokenRequestDto(
            realm: 'master',
            clientId: 'backend',
            clientSecret: 'secret',
            username: 'user@example.com',
            password: 'secret',
            grantType: OidcGrantType::PASSWORD,
        );

        $mapper = new ServiceTestMapper($profileDto, $loginDto);
        $service = $this->createService($httpClient, $mapper);
        $user = new ServiceTestUser('92a372d5-c338-4e77-a1b3-08771241036e');

        $createdUser = KeycloakUser::fromArray(
            [
                'id' => '92a372d5-c338-4e77-a1b3-08771241036e',
                'username' => 'user@example.com',
                'createdTimestamp' => 1_700_000_000_000,
            ],
        );

        $httpClient->queueResult('getRoles', []);
        $httpClient->queueResult('createUser', null);
        $httpClient->queueResult('getUsers', [$createdUser]);
        $httpClient->queueResult('getUserById', $createdUser);
        $httpClient->queueResult('resetPassword', null);

        $result = $service->createUser($user, new PasswordDto(plainPassword: 'secret'));

        self::assertSame($createdUser, $result);
        self::assertSame(
            ['createUser', 'getUsers', 'resetPassword', 'getRoles', 'getUserById'],
            array_map(static fn(array $call): string => $call['method'], $httpClient->getCalls()),
        );
    }

    public function testCreateUserReadsTheNewUserByTheIdKeycloakReturnsWithoutSearchingByEmail(): void
    {
        $httpClient = new TestKeycloakHttpClient();
        $service = $this->createService(
            $httpClient,
            new ServiceTestMapper($this->buildProfileDto(), $this->buildTokenRequestDto()),
        );
        $createdUser = KeycloakUser::fromArray(
            [
                'id' => '92a372d5-c338-4e77-a1b3-08771241036e',
                'username' => 'user@example.com',
                'createdTimestamp' => 1_700_000_000_000,
            ],
        );

        $httpClient->queueResult('createUser', Uuid::fromString('92a372d5-c338-4e77-a1b3-08771241036e'));
        $httpClient->queueResult('getUserById', $createdUser);
        $httpClient->queueResult('getRoles', []);
        $httpClient->queueResult('getUserById', $createdUser);

        $result = $service->createUserWithoutPassword(new ServiceTestUser('92a372d5-c338-4e77-a1b3-08771241036e'));

        self::assertSame($createdUser, $result);
        $calls = $httpClient->getCalls();
        self::assertSame(
            ['createUser', 'getUserById', 'getRoles', 'getUserById'],
            array_map(static fn(array $call): string => $call['method'], $calls),
        );
        $read = $calls[1]['args'][0];
        self::assertInstanceOf(GetUserByIdDto::class, $read);
        self::assertSame('92a372d5-c338-4e77-a1b3-08771241036e', $read->getUserId()->toString());
    }

    public function testCreateUserWithoutPasswordSendsRequiredActionsAndNoCredential(): void
    {
        $httpClient = new TestKeycloakHttpClient();
        $service = $this->createService(
            $httpClient,
            new ServiceTestMapper($this->buildProfileDto(), $this->buildTokenRequestDto()),
        );
        $createdUser = KeycloakUser::fromArray(
            [
                'id' => '92a372d5-c338-4e77-a1b3-08771241036e',
                'username' => 'user@example.com',
                'createdTimestamp' => 1_700_000_000_000,
                'requiredActions' => ['UPDATE_PASSWORD'],
            ],
        );

        $httpClient->queueResult('createUser', null);
        $httpClient->queueResult('getUsers', [$createdUser]);
        $httpClient->queueResult('getRoles', []);
        $httpClient->queueResult('getUserById', $createdUser);

        $result = $service->createUserWithoutPassword(new ServiceTestUser('92a372d5-c338-4e77-a1b3-08771241036e'));

        self::assertSame($createdUser, $result);
        $calls = $httpClient->getCalls();
        self::assertSame(
            ['createUser', 'getUsers', 'getRoles', 'getUserById'],
            array_map(static fn(array $call): string => $call['method'], $calls),
        );
        $dto = $calls[0]['args'][0];
        self::assertInstanceOf(CreateUserDto::class, $dto);
        $payload = $dto->toArray();
        self::assertSame(['UPDATE_PASSWORD'], $payload['requiredActions']);
        self::assertArrayNotHasKey('credentials', $payload);
    }

    public function testUpdateUserDelegatesToHttpClient(): void
    {
        $httpClient = new TestKeycloakHttpClient();
        $mappedUpdateDto = new UpdateUserDto(
            realm: 'master',
            profile: new UpdateUserProfileDto(
                username: 'user@example.com',
                email: 'new@example.com',
                firstName: 'New',
            ),
            localUserId: 1,
        );
        $mapper = new ServiceTestMapper(
            $this->buildProfileDto(),
            $this->buildTokenRequestDto(),
            updateUserDto: $mappedUpdateDto,
        );
        $service = $this->createService($httpClient, $mapper);
        $oldUserVersion = new ServiceTestUser(
            keycloakId: '92a372d5-c338-4e77-a1b3-08771241036e',
            email: 'old@example.com',
            firstName: 'Old',
        );
        $newUserVersion = new ServiceTestUser(
            keycloakId: '92a372d5-c338-4e77-a1b3-08771241036e',
            email: 'new@example.com',
            firstName: 'New',
        );
        $updatedUser = KeycloakUser::fromArray(
            [
                'id' => '92a372d5-c338-4e77-a1b3-08771241036e',
                'username' => 'user@example.com',
                'email' => 'new@example.com',
                'createdTimestamp' => 1_700_000_000_000,
            ],
        );

        $httpClient->queueResult('getRoles', []);
        $httpClient->queueResult('updateUser', null);
        $httpClient->queueResult('getUserById', $updatedUser);
        $httpClient->queueResult('getUserById', $updatedUser);

        $result = $service->updateUser($oldUserVersion, $newUserVersion);

        self::assertSame($updatedUser, $result);
        self::assertSame(
            ['updateUser', 'getUserById', 'getRoles', 'getUserById'],
            array_map(static fn(array $call): string => $call['method'], $httpClient->getCalls()),
        );
        /** @var UpdateUserDto $transportDto */
        $transportDto = $httpClient->getCalls()[0]['args'][0];
        self::assertSame($mappedUpdateDto->getProfile(), $transportDto->getProfile());
        self::assertSame($mappedUpdateDto->getLocalUserId(), $transportDto->getLocalUserId());
        self::assertSame('92a372d5-c338-4e77-a1b3-08771241036e', $transportDto->getUserId()?->toString());
        self::assertSame($oldUserVersion, $mapper->getCapturedOldUserForUpdate());
        self::assertSame($newUserVersion, $mapper->getCapturedNewUserForUpdate());
    }

    public function testUpdateUserAllowsLocalUsersWithoutStoredKeycloakId(): void
    {
        $httpClient = new TestKeycloakHttpClient();
        $mappedUpdateDto = new UpdateUserDto(
            realm: 'master',
            userId: Uuid::fromString('92a372d5-c338-4e77-a1b3-08771241036e'),
            profile: new UpdateUserProfileDto(
                username: 'user@example.com',
                email: 'new@example.com',
            ),
            localUserId: 'local-user-1',
        );
        $mapper = new ServiceTestMapper(
            $this->buildProfileDto(),
            $this->buildTokenRequestDto(),
            updateUserDto: $mappedUpdateDto,
            localUserIdAttributeName: 'app-user-id',
            localUserIdAttributeValue: 'mapped-user-id',
        );
        $service = $this->createService($httpClient, $mapper);
        $oldUserVersion = new ServiceTestUser(
            keycloakId: null,
            email: 'old@example.com',
            id: 'local-user-1',
        );
        $newUserVersion = new ServiceTestUser(
            keycloakId: null,
            email: 'new@example.com',
            id: 'local-user-1',
        );
        $updatedUser = KeycloakUser::fromArray(
            [
                'id' => '92a372d5-c338-4e77-a1b3-08771241036e',
                'username' => 'user@example.com',
                'email' => 'new@example.com',
                'createdTimestamp' => 1_700_000_000_000,
            ],
        );

        $httpClient->queueResult('getUsers', [$updatedUser]);
        $httpClient->queueResult('updateUser', null);
        $httpClient->queueResult('getUserById', $updatedUser);
        $httpClient->queueResult('getRoles', []);
        $httpClient->queueResult('getUserById', $updatedUser);

        $result = $service->updateUser($oldUserVersion, $newUserVersion);

        self::assertSame($updatedUser, $result);
        self::assertSame(
            ['getUsers', 'updateUser', 'getUserById', 'getRoles', 'getUserById'],
            array_map(static fn(array $call): string => $call['method'], $httpClient->getCalls()),
        );
        /** @var SearchUsersDto $searchDto */
        $searchDto = $httpClient->getCalls()[0]['args'][0];
        self::assertSame(['app-user-id' => 'mapped-user-id'], $searchDto->getCustomAttributes());
        /** @var UpdateUserDto $transportDto */
        $transportDto = $httpClient->getCalls()[1]['args'][0];
        self::assertSame('92a372d5-c338-4e77-a1b3-08771241036e', $transportDto->getUserId()?->toString());
        self::assertSame($mappedUpdateDto->getProfile(), $transportDto->getProfile());
        self::assertSame('local-user-1', $transportDto->getLocalUserId());
    }

    public function testUpdateUserUsesOldKeycloakIdWhenNewVersionDoesNotExposeIt(): void
    {
        $httpClient = new TestKeycloakHttpClient();
        $mappedUpdateDto = new UpdateUserDto(
            realm: 'master',
            profile: new UpdateUserProfileDto(
                username: 'user@example.com',
                email: 'new@example.com',
            ),
            localUserId: 1,
        );
        $mapper = new ServiceTestMapper(
            $this->buildProfileDto(),
            $this->buildTokenRequestDto(),
            updateUserDto: $mappedUpdateDto,
        );
        $service = $this->createService($httpClient, $mapper);
        $oldUserVersion = new ServiceTestUser(
            keycloakId: '92a372d5-c338-4e77-a1b3-08771241036e',
            email: 'old@example.com',
        );
        $newUserVersion = new ServiceTestUser(
            keycloakId: null,
            email: 'new@example.com',
        );
        $updatedUser = KeycloakUser::fromArray(
            [
                'id' => '92a372d5-c338-4e77-a1b3-08771241036e',
                'username' => 'user@example.com',
                'email' => 'new@example.com',
                'createdTimestamp' => 1_700_000_000_000,
            ],
        );

        $httpClient->queueResult('getRoles', []);
        $httpClient->queueResult('updateUser', null);
        $httpClient->queueResult('getUserById', $updatedUser);
        $httpClient->queueResult('getUserById', $updatedUser);

        $result = $service->updateUser($oldUserVersion, $newUserVersion);

        self::assertSame($updatedUser, $result);
        self::assertSame(
            ['updateUser', 'getUserById', 'getRoles', 'getUserById'],
            array_map(static fn(array $call): string => $call['method'], $httpClient->getCalls()),
        );
        /** @var UpdateUserDto $transportDto */
        $transportDto = $httpClient->getCalls()[0]['args'][0];
        self::assertSame('92a372d5-c338-4e77-a1b3-08771241036e', $transportDto->getUserId()?->toString());
    }

    public function testCreateUserCreatesMissingRolesAndAssignsThemToUser(): void
    {
        $httpClient = new TestKeycloakHttpClient();

        $profileDto = new CreateUserProfileDto(
            username: 'user@example.com',
            email: 'user@example.com',
            emailVerified: true,
            enabled: true,
            firstName: 'User',
            lastName: 'Example',
            realm: 'master',
        );
        $mapper = new ServiceTestMapper(
            $profileDto,
            $this->buildTokenRequestDto(),
            createUserRolesDto: new UserRolesDto(
                realm: 'master',
                roles: [
                    new RoleDto(name: 'existing-role'),
                    new RoleDto(name: 'missing-role', description: 'Role for test'),
                ],
            ),
        );
        $service = $this->createService($httpClient, $mapper);
        $user = new ServiceTestUser('92a372d5-c338-4e77-a1b3-08771241036e');

        $createdUser = KeycloakUser::fromArray(
            [
                'id' => '92a372d5-c338-4e77-a1b3-08771241036e',
                'username' => 'user@example.com',
                'createdTimestamp' => 1_700_000_000_000,
            ],
        );
        $existingRole = new RoleDto(
            id: Uuid::fromString('7426cf8e-5827-4eb1-bcc7-b3eaaa703bb8'),
            name: 'existing-role',
            composite: false,
            clientRole: false,
            containerId: Uuid::fromString('992b5dcf-1cdc-4b69-8fe2-0beaec437b17'),
        );
        $missingRole = new RoleDto(
            id: Uuid::fromString('3e7f40af-e8d4-4ead-bb8b-b034e95ffad8'),
            name: 'missing-role',
            description: 'Role for test',
            composite: false,
            clientRole: false,
            containerId: Uuid::fromString('992b5dcf-1cdc-4b69-8fe2-0beaec437b17'),
        );

        $httpClient->queueResult('getRoles', [$existingRole]);
        $httpClient->queueResult('getRoles', [$existingRole, $missingRole]);
        $httpClient->queueResult('createUser', null);
        $httpClient->queueResult('getUsers', [$createdUser]);
        $httpClient->queueResult('getUserById', $createdUser);
        $httpClient->queueResult('resetPassword', null);
        $httpClient->queueResult('createRole', null);
        $httpClient->queueResult('assignRolesToUser', null);

        $result = $service->createUser($user, new PasswordDto(plainPassword: 'secret'));

        self::assertSame($createdUser, $result);
        self::assertSame(
            [
                'createUser',
                'getUsers',
                'resetPassword',
                'getRoles',
                'createRole',
                'getRoles',
                'assignRolesToUser',
                'getUserById',
            ],
            array_map(static fn(array $call): string => $call['method'], $httpClient->getCalls()),
        );
        self::assertSame('missing-role', self::argOf($httpClient, 4, CreateRoleDto::class)->getRole()->getName());
        /** @var AssignUserRolesDto $assignRolesDto */
        $assignRolesDto = $httpClient->getCalls()[6]['args'][0];
        self::assertSame(
            [$existingRole, $missingRole],
            $assignRolesDto->getRoles(),
        );
    }

    public function testCreateUserSkipsRoleSyncWhenMapperReturnsNoRoles(): void
    {
        $httpClient = new TestKeycloakHttpClient();
        $profileDto = new CreateUserProfileDto(
            username: 'user@example.com',
            email: 'user@example.com',
            emailVerified: true,
            enabled: true,
            firstName: 'User',
            lastName: 'Example',
            realm: 'master',
        );
        $mapper = new ServiceTestMapper(
            $profileDto,
            $this->buildTokenRequestDto(),
            createUserRolesDto: new UserRolesDto(realm: 'master', roles: []),
        );
        $service = $this->createService($httpClient, $mapper);
        $user = new ServiceTestUser(
            keycloakId: '92a372d5-c338-4e77-a1b3-08771241036e',
            roles: ['missing-role'],
        );

        $createdUser = KeycloakUser::fromArray(
            [
                'id' => '92a372d5-c338-4e77-a1b3-08771241036e',
                'username' => 'user@example.com',
                'createdTimestamp' => 1_700_000_000_000,
            ],
        );

        $httpClient->queueResult('getRoles', []);
        $httpClient->queueResult('createUser', null);
        $httpClient->queueResult('getUsers', [$createdUser]);
        $httpClient->queueResult('getUserById', $createdUser);
        $httpClient->queueResult('resetPassword', null);

        $result = $service->createUser($user, new PasswordDto(plainPassword: 'secret'));

        self::assertSame($createdUser, $result);
        self::assertSame(
            ['createUser', 'getUsers', 'resetPassword', 'getRoles', 'getUserById'],
            array_map(static fn(array $call): string => $call['method'], $httpClient->getCalls()),
        );
    }

    public function testUpdateUserSynchronizesRoleMappings(): void
    {
        $httpClient = new TestKeycloakHttpClient();
        $mappedUpdateDto = new UpdateUserDto(
            realm: 'master',
            userId: Uuid::fromString('92a372d5-c338-4e77-a1b3-08771241036e'),
            profile: new UpdateUserProfileDto(
                username: 'user@example.com',
                email: 'new@example.com',
                firstName: 'New',
            ),
            localUserId: 1,
        );
        $mapper = new ServiceTestMapper(
            $this->buildProfileDto(),
            $this->buildTokenRequestDto(),
            updateUserDto: $mappedUpdateDto,
        );
        $service = $this->createService($httpClient, $mapper);
        $oldUserVersion = new ServiceTestUser(
            keycloakId: '92a372d5-c338-4e77-a1b3-08771241036e',
            roles: ['role-old'],
        );
        $newUserVersion = new ServiceTestUser(
            keycloakId: '92a372d5-c338-4e77-a1b3-08771241036e',
            roles: ['role-new'],
        );
        $updatedUser = KeycloakUser::fromArray(
            [
                'id' => '92a372d5-c338-4e77-a1b3-08771241036e',
                'username' => 'user@example.com',
                'email' => 'new@example.com',
                'createdTimestamp' => 1_700_000_000_000,
            ],
        );
        $roleOld = new RoleDto(
            id: Uuid::fromString('e95d307d-ef1c-4151-8d4b-11376ef7e307'),
            name: 'role-old',
            composite: false,
            clientRole: false,
            containerId: Uuid::fromString('992b5dcf-1cdc-4b69-8fe2-0beaec437b17'),
        );
        $roleNew = new RoleDto(
            id: Uuid::fromString('246657bd-17c7-4f9d-9ecf-98920f099ad6'),
            name: 'role-new',
            composite: false,
            clientRole: false,
            containerId: Uuid::fromString('992b5dcf-1cdc-4b69-8fe2-0beaec437b17'),
        );

        $httpClient->queueResult('getRoles', [$roleOld, $roleNew]);
        $httpClient->queueResult('updateUser', null);
        $httpClient->queueResult('getUserById', $updatedUser);
        $httpClient->queueResult('getUserById', $updatedUser);
        $httpClient->queueResult('getAvailableUserRoles', [$roleNew]);
        $httpClient->queueResult('assignRolesToUser', null);
        $httpClient->queueResult('unassignRolesFromUser', null);

        $result = $service->updateUser($oldUserVersion, $newUserVersion);

        self::assertSame($updatedUser, $result);
        self::assertSame(
            [
                'updateUser',
                'getUserById',
                'getRoles',
                'getAvailableUserRoles',
                'assignRolesToUser',
                'unassignRolesFromUser',
                'getUserById',
            ],
            array_map(static fn(array $call): string => $call['method'], $httpClient->getCalls()),
        );
        /** @var AssignUserRolesDto $assignRolesToUserDto */
        $assignRolesToUserDto = $httpClient->getCalls()[4]['args'][0];
        /** @var AssignUserRolesDto $unassignRolesFromUserDto */
        $unassignRolesFromUserDto = $httpClient->getCalls()[5]['args'][0];
        self::assertSame([$roleNew], $assignRolesToUserDto->getRoles());
        self::assertSame([$roleOld], $unassignRolesFromUserDto->getRoles());
    }

    public function testUpdateUserFailsWhenDesiredRoleIsNotAssignableForUser(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs('Role "role-new" cannot be resolved in Keycloak available roles.');

        $httpClient = new TestKeycloakHttpClient();
        $mappedUpdateDto = new UpdateUserDto(
            realm: 'master',
            userId: Uuid::fromString('92a372d5-c338-4e77-a1b3-08771241036e'),
            profile: new UpdateUserProfileDto(
                username: 'user@example.com',
                email: 'new@example.com',
            ),
            localUserId: 1,
        );
        $mapper = new ServiceTestMapper(
            $this->buildProfileDto(),
            $this->buildTokenRequestDto(),
            updateUserDto: $mappedUpdateDto,
        );
        $service = $this->createService($httpClient, $mapper);
        $oldUserVersion = new ServiceTestUser(
            keycloakId: '92a372d5-c338-4e77-a1b3-08771241036e',
            roles: [],
        );
        $newUserVersion = new ServiceTestUser(
            keycloakId: '92a372d5-c338-4e77-a1b3-08771241036e',
            roles: ['role-new'],
        );
        $roleNew = new RoleDto(
            id: Uuid::fromString('246657bd-17c7-4f9d-9ecf-98920f099ad6'),
            name: 'role-new',
            composite: false,
            clientRole: false,
            containerId: Uuid::fromString('992b5dcf-1cdc-4b69-8fe2-0beaec437b17'),
        );

        $updatedUser = KeycloakUser::fromArray(
            [
                'id' => '92a372d5-c338-4e77-a1b3-08771241036e',
                'username' => 'user@example.com',
                'email' => 'new@example.com',
                'createdTimestamp' => 1_700_000_000_000,
            ],
        );

        $httpClient->queueResult('getRoles', [$roleNew]);
        $httpClient->queueResult('updateUser', null);
        $httpClient->queueResult('getUserById', $updatedUser);
        $httpClient->queueResult('getAvailableUserRoles', []);

        $service->updateUser($oldUserVersion, $newUserVersion);
    }

    public function testUpdateUserRejectsDifferentIds(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs('Old and new user versions must reference the same Keycloak user id.');

        $httpClient = new TestKeycloakHttpClient();
        $mapper = new ServiceTestMapper(
            $this->buildProfileDto(),
            $this->buildTokenRequestDto(),
        );
        $service = $this->createService($httpClient, $mapper);

        $oldUserVersion = new ServiceTestUser(keycloakId: '92a372d5-c338-4e77-a1b3-08771241036e');
        $newUserVersion = new ServiceTestUser(keycloakId: 'd15f15d4-c107-4a99-8281-8b2a7d7c6d6a');

        $service->updateUser($oldUserVersion, $newUserVersion);
    }

    public function testUpdateUserRejectsDifferentLocalIds(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs('Old and new user versions must reference the same local user id.');

        $httpClient = new TestKeycloakHttpClient();
        $mapper = new ServiceTestMapper(
            $this->buildProfileDto(),
            $this->buildTokenRequestDto(),
        );
        $service = $this->createService($httpClient, $mapper);

        $oldUserVersion = new ServiceTestUser(keycloakId: null, id: 1001);
        $newUserVersion = new ServiceTestUser(keycloakId: null, id: 1002);

        $service->updateUser($oldUserVersion, $newUserVersion);
    }

    public function testDeleteUserUsesMapperAndHttpClient(): void
    {
        $httpClient = new TestKeycloakHttpClient();

        $mapper = new ServiceTestMapper(
            $this->buildProfileDto(),
            $this->buildTokenRequestDto(),
        );

        $service = $this->createService($httpClient, $mapper);
        $user = new ServiceTestUser('92a372d5-c338-4e77-a1b3-08771241036e');

        $httpClient->queueResult('deleteUser', null);
        $service->deleteUser($user);

        $calls = $httpClient->getCalls();
        self::assertCount(1, $calls);
        self::assertSame('deleteUser', $calls[0]['method']);
        self::assertSame('master', self::argOf($httpClient, 0, DeleteUserDto::class)->getRealm());
        self::assertSame(
            $user->getKeycloakId(),
            self::argOf($httpClient, 0, DeleteUserDto::class)->getUserId()?->toString(),
        );
    }

    public function testDeleteUserFallsBackToLocalUserIdLookup(): void
    {
        $httpClient = new TestKeycloakHttpClient();

        $mapper = new ServiceTestMapper(
            $this->buildProfileDto(),
            $this->buildTokenRequestDto(),
            localUserIdAttributeName: 'app-user-id',
            localUserIdAttributeValue: 'mapped-user-id',
        );

        $service = $this->createService($httpClient, $mapper);
        $user = new ServiceTestUser(keycloakId: null, id: 'local-user-1');
        $keycloakUser = KeycloakUser::fromArray(
            [
                'id' => '92a372d5-c338-4e77-a1b3-08771241036e',
                'username' => 'user@example.com',
                'createdTimestamp' => 1_700_000_000_000,
            ],
        );

        $httpClient->queueResult('getUsers', [$keycloakUser]);
        $httpClient->queueResult('deleteUser', null);

        $service->deleteUser($user);

        self::assertSame(
            ['getUsers', 'deleteUser'],
            array_map(static fn(array $call): string => $call['method'], $httpClient->getCalls()),
        );
        /** @var SearchUsersDto $searchDto */
        $searchDto = $httpClient->getCalls()[0]['args'][0];
        self::assertSame(['app-user-id' => 'mapped-user-id'], $searchDto->getCustomAttributes());
        self::assertSame(
            '92a372d5-c338-4e77-a1b3-08771241036e',
            self::argOf($httpClient, 1, DeleteUserDto::class)->getUserId()?->toString(),
        );
    }

    public function testFindUserResolvesRealmFromMapperAndUsesKeycloakIdLookup(): void
    {
        $httpClient = new TestKeycloakHttpClient();
        $mapper = new ServiceTestMapper(
            $this->buildProfileDto(),
            $this->buildTokenRequestDto(),
        );
        $service = $this->createService($httpClient, $mapper);
        $user = new ServiceTestUser('92a372d5-c338-4e77-a1b3-08771241036e');
        $expectedUser = KeycloakUser::fromArray(
            [
                'id' => '92a372d5-c338-4e77-a1b3-08771241036e',
                'username' => 'user@example.com',
                'createdTimestamp' => 1_700_000_000_000,
            ],
        );

        $httpClient->queueResult('getUserById', $expectedUser);

        $result = $service->findUser($user);

        self::assertSame($expectedUser, $result);
        self::assertSame(
            ['getUserById'],
            array_map(static fn(array $call): string => $call['method'], $httpClient->getCalls()),
        );
        self::assertSame('master', self::argOf($httpClient, 0, GetUserByIdDto::class)->getRealm());
        self::assertSame(
            $user->getKeycloakId(),
            self::argOf($httpClient, 0, GetUserByIdDto::class)->getUserId()->toString(),
        );
    }

    public function testFindUserFallsBackToLocalUserIdLookup(): void
    {
        $httpClient = new TestKeycloakHttpClient();
        $mapper = new ServiceTestMapper(
            $this->buildProfileDto(),
            $this->buildTokenRequestDto(),
            localUserIdAttributeName: 'app-user-id',
            localUserIdAttributeValue: 'mapped-user-id',
        );
        $service = $this->createService($httpClient, $mapper);
        $user = new ServiceTestUser(keycloakId: null, id: 'local-user-1');
        $expectedUser = KeycloakUser::fromArray(
            [
                'id' => '92a372d5-c338-4e77-a1b3-08771241036e',
                'username' => 'user@example.com',
                'createdTimestamp' => 1_700_000_000_000,
            ],
        );

        $httpClient->queueResult('getUsers', [$expectedUser]);
        $httpClient->queueResult('getUserById', $expectedUser);

        $result = $service->findUser($user);

        self::assertSame($expectedUser, $result);
        self::assertSame(
            ['getUsers', 'getUserById'],
            array_map(static fn(array $call): string => $call['method'], $httpClient->getCalls()),
        );
        /** @var SearchUsersDto $searchDto */
        $searchDto = $httpClient->getCalls()[0]['args'][0];
        self::assertSame('master', $searchDto->getRealm());
        self::assertSame(['app-user-id' => 'mapped-user-id'], $searchDto->getCustomAttributes());
        self::assertSame(
            '92a372d5-c338-4e77-a1b3-08771241036e',
            self::argOf($httpClient, 1, GetUserByIdDto::class)->getUserId()->toString(),
        );
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function localIdMatchesProvider(): iterable
    {
        yield 'none' => [0];
        yield 'one' => [1];
        yield 'two: not unique' => [2];
    }

    #[DataProvider('localIdMatchesProvider')]
    public function testFindUsersByLocalIdSearchesTheAttributeEvenWithAKeycloakIdAndGivesEveryMatch(int $matches): void
    {
        $httpClient = new TestKeycloakHttpClient();
        $mapper = new ServiceTestMapper(
            $this->buildProfileDto(),
            $this->buildTokenRequestDto(),
            localUserIdAttributeName: 'app-user-id',
            localUserIdAttributeValue: 'mapped-user-id',
        );
        $service = $this->createService($httpClient, $mapper);
        $found = array_map(
            static fn(int $i): KeycloakUser => KeycloakUser::fromArray([
                'id' => sprintf('92a372d5-c338-4e77-a1b3-%012d', $i),
                'username' => 'user' . $i . '@example.com',
                'createdTimestamp' => 1_700_000_000_000,
            ]),
            $matches === 0 ? [] : range(1, $matches),
        );
        $httpClient->queueResult('getUsers', $found);

        $result = $service->findUsersByLocalId(
            new ServiceTestUser('92a372d5-c338-4e77-a1b3-08771241036e', id: 'local-1'),
        );

        self::assertSame($found, $result);
        $calls = $httpClient->getCalls();
        self::assertCount(1, $calls);
        $search = $calls[0]['args'][0];
        self::assertInstanceOf(SearchUsersDto::class, $search);
        self::assertSame(['app-user-id' => 'mapped-user-id'], $search->getCustomAttributes());
        self::assertSame(2, $search->getQueryParameters()['max']);
        self::assertSame('true', $search->getQueryParameters()['exact']);
    }

    public function testFindUsersByLocalIdRefusesAnEmptyLocalId(): void
    {
        $httpClient = new TestKeycloakHttpClient();
        $service = $this->createService($httpClient, new ServiceTestMapper(
            $this->buildProfileDto(),
            $this->buildTokenRequestDto(),
            localUserIdAttributeName: 'app-user-id',
            localUserIdAttributeValue: '',
        ));

        $this->expectException(LogicException::class);
        $service->findUsersByLocalId(new ServiceTestUser(keycloakId: null, id: 'local-1'));
    }

    public function testFindUserFailsWhenLocalUserIdLookupDoesNotMatchExactlyOneUser(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs(
            'Expected exactly one Keycloak user with app-user-id "mapped-user-id" in realm "master" during findUser,'
            . ' got 0.',
        );

        $httpClient = new TestKeycloakHttpClient();
        $mapper = new ServiceTestMapper(
            $this->buildProfileDto(),
            $this->buildTokenRequestDto(),
            localUserIdAttributeName: 'app-user-id',
            localUserIdAttributeValue: 'mapped-user-id',
        );
        $service = $this->createService($httpClient, $mapper);
        $user = new ServiceTestUser(keycloakId: null, id: 'local-user-1');

        $httpClient->queueResult('getUsers', []);

        $service->findUser($user);
    }

    public function testSearchUsersDelegatesToUserManagementService(): void
    {
        $httpClient = new TestKeycloakHttpClient();
        $mapper = new ServiceTestMapper(
            $this->buildProfileDto(),
            $this->buildTokenRequestDto(),
        );
        $service = $this->createService($httpClient, $mapper);
        $dto = new SearchUsersDto(
            realm: 'master',
            email: 'user@example.com',
            exact: true,
        );
        $expectedUsers = [
            KeycloakUser::fromArray(
                [
                    'id' => '92a372d5-c338-4e77-a1b3-08771241036e',
                    'username' => 'user@example.com',
                    'createdTimestamp' => 1_700_000_000_000,
                ],
            ),
        ];

        $httpClient->queueResult('getUsers', $expectedUsers);

        $result = $service->searchUsers($dto);

        self::assertSame($expectedUsers, $result);
        self::assertSame(
            ['getUsers'],
            array_map(static fn(array $call): string => $call['method'], $httpClient->getCalls()),
        );
        self::assertSame($dto, $httpClient->getCalls()[0]['args'][0]);
    }

    public function testFindUserByIdDelegatesToUserManagementService(): void
    {
        $httpClient = new TestKeycloakHttpClient();
        $mapper = new ServiceTestMapper(
            $this->buildProfileDto(),
            $this->buildTokenRequestDto(),
        );
        $service = $this->createService($httpClient, $mapper);
        $expectedUser = KeycloakUser::fromArray(
            [
                'id' => '92a372d5-c338-4e77-a1b3-08771241036e',
                'username' => 'user@example.com',
                'createdTimestamp' => 1_700_000_000_000,
            ],
        );
        $userId = Uuid::fromString('92a372d5-c338-4e77-a1b3-08771241036e');

        $httpClient->queueResult('getUserById', $expectedUser);

        $result = $service->findUserById('master', $userId);

        self::assertSame($expectedUser, $result);
        self::assertSame(
            ['getUserById'],
            array_map(static fn(array $call): string => $call['method'], $httpClient->getCalls()),
        );
        self::assertSame('master', self::argOf($httpClient, 0, GetUserByIdDto::class)->getRealm());
        self::assertSame(
            $userId->toString(),
            self::argOf($httpClient, 0, GetUserByIdDto::class)->getUserId()->toString(),
        );
    }

    public function testEnsureUserIdentifierAttributeDelegatesToUnderlyingServices(): void
    {
        $httpClient = new TestKeycloakHttpClient();
        $mapper = new ServiceTestMapper(
            $this->buildProfileDto(),
            $this->buildTokenRequestDto(),
        );
        $service = $this->createService($httpClient, $mapper);

        $httpClient->queueResult(
            'getUserProfile',
            new UserProfileDto(
                attributes: [
                    new AttributeDto(
                        name: 'external-user-id',
                        displayName: 'External user id',
                    ),
                ],
            ),
        );
        $httpClient->queueResult('getClientScopes', []);

        $this->expectException(LogicException::class);

        $service->ensureUserIdentifierAttribute(
            realm: 'master',
            dto: new EnsureUserIdentifierAttributeDto(
                attributeName: 'external-user-id',
                displayName: 'External user id',
                createIfMissing: false,
                exposeInJwt: true,
            ),
        );
    }

    public function testGetAvailableRealmsDelegatesToHttpClient(): void
    {
        $httpClient = new TestKeycloakHttpClient();
        $mapper = new ServiceTestMapper(
            $this->buildProfileDto(),
            $this->buildTokenRequestDto(),
        );
        $service = $this->createService($httpClient, $mapper);

        $httpClient->queueResult('getAvailableRealms', ['master']);

        self::assertSame(['master'], $service->getAvailableRealms());
    }

    public function testVerifyJwtReturnsFalseForMalformedToken(): void
    {
        $httpClient = new TestKeycloakHttpClient();
        $mapper = new ServiceTestMapper(
            $this->buildProfileDto(),
            $this->buildTokenRequestDto(),
        );
        $service = $this->createService($httpClient, $mapper);

        self::assertFalse($service->verifyJwt(
            'malformed.jwt.token',
            ['http://localhost:8080/realms/master'],
            ['account'],
        ));
        self::assertSame([], $httpClient->getCalls());
    }

    public function testVerifyJwtReturnsTrueForValidToken(): void
    {
        $httpClient = new TestKeycloakHttpClient();
        $mapper = new ServiceTestMapper(
            $this->buildProfileDto(),
            $this->buildTokenRequestDto(),
        );
        $service = $this->createService($httpClient, $mapper);

        $bundle = $this->buildSignedTokenAndJwks(realm: 'master');
        $httpClient->queueResult(
            'getOpenIdConfiguration',
            new OpenIdConfigurationDto(
                issuer: 'http://localhost:8080/realms/master',
                jwksUri: 'http://localhost:8080/realms/master/protocol/openid-connect/certs',
            ),
        );
        $httpClient->queueResult('findSigningKey', $bundle['jwks']->findSigningKey(kid: 'test-kid', alg: 'RS256'));

        self::assertTrue($service->verifyJwt(
            $bundle['jwt'],
            ['http://localhost:8080/realms/master'],
            ['account'],
        ));
        self::assertSame(
            [
                [
                    'method' => 'getOpenIdConfiguration',
                    'args' => ['master', true],
                ],
                [
                    'method' => 'findSigningKey',
                    'args' => ['master', 'test-kid', 'RS256'],
                ],
            ],
            $httpClient->getCalls(),
        );
    }

    /**
     * @param list<string> $issuers
     * @param list<string> $audiences
     */
    #[DataProvider('unacceptableJwtPolicies')]
    public function testVerifyJwtAppliesCallerIssuerAndAudienceRestrictions(array $issuers, array $audiences): void
    {
        $httpClient = new TestKeycloakHttpClient();
        $mapper = new ServiceTestMapper($this->buildProfileDto(), $this->buildTokenRequestDto());
        $service = $this->createService($httpClient, $mapper);
        $bundle = $this->buildSignedTokenAndJwks(realm: 'master');

        self::assertFalse($service->verifyJwt($bundle['jwt'], $issuers, $audiences));
        self::assertSame([], $httpClient->getCalls());
    }

    /** @return iterable<string, array{list<string>, list<string>}> */
    public static function unacceptableJwtPolicies(): iterable
    {
        yield 'issuer mismatch' => [['https://another.example.test/realms/master'], ['account']];
        yield 'audience mismatch despite matching azp' => [['http://localhost:8080/realms/master'], ['backend']];
    }

    public function testVerifyJwtReturnsFalseWhenOpenIdConfigurationRequestFails(): void
    {
        $httpClient = new TestKeycloakHttpClient();
        $mapper = new ServiceTestMapper(
            $this->buildProfileDto(),
            $this->buildTokenRequestDto(),
        );
        $service = $this->createService($httpClient, $mapper);

        $bundle = $this->buildSignedTokenAndJwks(realm: 'master');
        $httpClient->queueResult(
            'getOpenIdConfiguration',
            new RuntimeException('OpenID configuration is unavailable'),
        );

        self::assertFalse($service->verifyJwt(
            $bundle['jwt'],
            ['http://localhost:8080/realms/master'],
            ['account'],
        ));
        self::assertSame(
            [
                [
                    'method' => 'getOpenIdConfiguration',
                    'args' => ['master', true],
                ],
            ],
            $httpClient->getCalls(),
        );
    }

    public function testLoginUserDelegatesToHttpClient(): void
    {
        $httpClient = new TestKeycloakHttpClient();
        $tokenRequest = $this->buildTokenRequestDto();
        $plainPassword = 'SecretPassword!2026';

        $mapper = new ServiceTestMapper($this->buildProfileDto(), $tokenRequest);
        $service = $this->createService($httpClient, $mapper);
        $user = new ServiceTestUser('92a372d5-c338-4e77-a1b3-08771241036e');

        $tokenResponse = $this->buildTokenResponseDto();
        $httpClient->queueResult('requestOidcToken', $tokenResponse);

        $result = $service->loginUser($user, $plainPassword);

        self::assertSame($tokenResponse, $result);
        self::assertSame('requestOidcToken', $httpClient->getCalls()[0]['method']);
        self::assertSame($plainPassword, $mapper->getCapturedPlainPassword());
    }

    public function testRefreshTokenDelegatesToHttpClient(): void
    {
        $httpClient = new TestKeycloakHttpClient();

        $mapper = new ServiceTestMapper(
            $this->buildProfileDto(),
            $this->buildTokenRequestDto(),
        );

        $service = $this->createService($httpClient, $mapper);

        $refreshDto = new OidcTokenRequestDto(
            realm: 'master',
            clientId: 'backend',
            clientSecret: 'secret',
            refreshToken: 'refresh-token',
            grantType: OidcGrantType::REFRESH_TOKEN,
        );

        $tokenResponse = $this->buildTokenResponseDto();
        $httpClient->queueResult('requestOidcToken', $tokenResponse);

        $result = $service->refreshToken($refreshDto);

        self::assertSame($tokenResponse, $result);
        self::assertSame('requestOidcToken', $httpClient->getCalls()[0]['method']);
    }

    private function buildProfileDto(): CreateUserProfileDto
    {
        return new CreateUserProfileDto(
            username: 'user@example.com',
            email: 'user@example.com',
            emailVerified: true,
            enabled: true,
            firstName: 'User',
            lastName: 'Example',
            realm: 'master',
        );
    }

    private function buildTokenRequestDto(): OidcTokenRequestDto
    {
        return new OidcTokenRequestDto(
            realm: 'master',
            clientId: 'backend',
            clientSecret: 'secret',
            username: 'user@example.com',
            password: 'secret',
            grantType: OidcGrantType::PASSWORD,
        );
    }

    private function buildTokenResponseDto(): OidcTokenResponseDto
    {
        return new OidcTokenResponseDto(
            accessToken: JsonWebToken::fromRawToken(JwtTestFactory::buildJwtToken()),
            expiresIn: 3600,
            refreshExpiresIn: 0,
            tokenType: 'Bearer',
            nonBeforePolicy: 0,
            scope: 'email profile',
        );
    }

    /**
     * @return array{jwt: string, jwks: JwksDto}
     */
    private function buildSignedTokenAndJwks(string $realm): array
    {
        $privateKey = openssl_pkey_new(
            [
                'private_key_bits' => 2048,
                'private_key_type' => OPENSSL_KEYTYPE_RSA,
            ],
        );
        self::assertInstanceOf(OpenSSLAsymmetricKey::class, $privateKey);

        $certificateBody = $this->buildCertificateBody(privateKey: $privateKey);
        $keyDetails = openssl_pkey_get_details(key: $privateKey);
        self::assertIsArray($keyDetails);
        self::assertArrayHasKey('rsa', $keyDetails);
        self::assertIsArray($keyDetails['rsa']);
        self::assertArrayHasKey('n', $keyDetails['rsa']);
        self::assertArrayHasKey('e', $keyDetails['rsa']);
        self::assertIsString($keyDetails['rsa']['n']);
        self::assertIsString($keyDetails['rsa']['e']);

        $header = [
            'alg' => 'RS256',
            'typ' => 'JWT',
            'kid' => 'test-kid',
        ];
        $payload = [
            'exp' => time() + 3600,
            'iat' => time(),
            'jti' => 'f9b4b801-bb78-4167-be60-b42d453332e7',
            'iss' => 'http://localhost:8080/realms/' . $realm,
            'aud' => ['account'],
            'sub' => '92a372d5-c338-4e77-a1b3-08771241036e',
            'typ' => 'Bearer',
            'azp' => 'backend',
            'acr' => 1,
            'realm_access' => ['roles' => ['role']],
            'resource_access' => [
                'backend' => ['roles' => ['role']],
                'account' => ['roles' => ['role']],
            ],
            'scope' => 'email profile',
            'email_verified' => true,
            'clientHost' => '127.0.0.1',
            'preferred_username' => 'user@example.com',
            'clientAddress' => '127.0.0.1',
            'client_id' => 'backend',
        ];

        $headerEncoded = $this->base64UrlEncode(value: json_encode($header, JSON_THROW_ON_ERROR));
        $payloadEncoded = $this->base64UrlEncode(value: json_encode($payload, JSON_THROW_ON_ERROR));

        $signingInput = $headerEncoded . '.' . $payloadEncoded;
        $signature = '';
        $isSigned = openssl_sign(
            data: $signingInput,
            signature: $signature,
            private_key: $privateKey,
            algorithm: OPENSSL_ALGO_SHA256,
        );
        self::assertTrue($isSigned);
        self::assertIsString($signature);

        $jwt = $signingInput . '.' . $this->base64UrlEncode(value: $signature);
        $jwks = new JwksDto(
            keys: [
                new JwkDto(
                    kty: 'RSA',
                    kid: 'test-kid',
                    use: 'sig',
                    alg: 'RS256',
                    n: $this->base64UrlEncode(value: $keyDetails['rsa']['n']),
                    e: $this->base64UrlEncode(value: $keyDetails['rsa']['e']),
                    x5c: [$certificateBody],
                ),
            ],
        );

        return [
            'jwt' => $jwt,
            'jwks' => $jwks,
        ];
    }

    private function buildCertificateBody(OpenSSLAsymmetricKey $privateKey): string
    {
        // openssl_csr_new() takes the key by reference; a copy keeps $privateKey typed.
        $csrKey = $privateKey;
        $csr = openssl_csr_new(
            distinguished_names: ['commonName' => 'localhost'],
            private_key: $csrKey,
            options: ['digest_alg' => 'sha256'],
        );
        self::assertInstanceOf(\OpenSSLCertificateSigningRequest::class, $csr);

        $certificate = openssl_csr_sign(
            csr: $csr,
            ca_certificate: null,
            private_key: $privateKey,
            days: 1,
            options: ['digest_alg' => 'sha256'],
        );
        self::assertNotFalse($certificate);

        $certificatePem = '';
        $isExported = openssl_x509_export(certificate: $certificate, output: $certificatePem);
        self::assertTrue($isExported);
        self::assertIsString($certificatePem);

        $certificateBody = preg_replace(
            pattern: '/-----BEGIN CERTIFICATE-----|-----END CERTIFICATE-----|\\s+/',
            replacement: '',
            subject: $certificatePem,
        );
        self::assertIsString($certificateBody);
        self::assertNotSame('', $certificateBody);

        return $certificateBody;
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function createService(
        TestKeycloakHttpClient $httpClient,
        ServiceTestMapper $mapper,
    ): KeycloakServiceInterface {
        $factory = new KeycloakServiceFactory();

        return $factory->create(
            httpClient: $httpClient,
            mappers: [$mapper],
        );
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    private static function argOf(TestKeycloakHttpClient $httpClient, int $call, string $class): object
    {
        $argument = $httpClient->getCalls()[$call]['args'][0] ?? null;
        self::assertInstanceOf($class, $argument);

        return $argument;
    }
}
