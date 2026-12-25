<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Tests\Service;

use Apacheborys\KeycloakPhpClient\DTO\PasswordDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Oidc\OidcTokenRequestDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\CreateUserProfileDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\DeleteUserDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\ResetUserPasswordDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\SearchUsersDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\UpdateUserDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\UpdateUserProfileDto;
use Apacheborys\KeycloakPhpClient\Entity\KeycloakUser;
use Apacheborys\KeycloakPhpClient\Http\Test\TestKeycloakHttpClient;
use Apacheborys\KeycloakPhpClient\Service\KeycloakServiceFactory;
use Apacheborys\KeycloakPhpClient\Service\KeycloakServiceInterface;
use Apacheborys\KeycloakPhpClient\Tests\Service\Fixtures\ServiceTestMapper;
use Apacheborys\KeycloakPhpClient\Tests\Service\Fixtures\ServiceTestUser;
use Apacheborys\KeycloakPhpClient\ValueObject\OidcGrantType;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;

/**
 * A mapper that disagrees with itself (another realm, another user) must never reach a write: these guards are what
 * keeps a buggy mapper from changing or deleting the wrong Keycloak user.
 */
final class UserManagementGuardsTest extends TestCase
{
    private const string KEYCLOAK_ID = '92a372d5-c338-4e77-a1b3-08771241036e';
    private const string OTHER_KEYCLOAK_ID = 'd15f15d4-c107-4a99-8281-8b2a7d7c6d6a';

    public function testCreateSetsAPermanentPasswordOnTheUserFoundByExactEmail(): void
    {
        $http = new TestKeycloakHttpClient();
        $created = $this->keycloakUser();
        $http->queueResult('createUser', null);
        $http->queueResult('getUsers', [$created]);
        $http->queueResult('resetPassword', null);
        $http->queueResult('getRoles', []);
        $http->queueResult('getUserById', $created);

        $this->service($http, new ServiceTestMapper($this->profile('master'), $this->login()))
            ->createUser(new ServiceTestUser(self::KEYCLOAK_ID), new PasswordDto(plainPassword: 'secret'));

        $search = $this->argument($http, 'getUsers');
        self::assertInstanceOf(SearchUsersDto::class, $search);
        $exact = $search->getQueryParameters()['exact'] ?? null;
        self::assertSame('true', $exact, 'a partial e-mail match is not the user');
        $reset = $this->argument($http, 'resetPassword');
        self::assertInstanceOf(ResetUserPasswordDto::class, $reset);
        self::assertFalse($reset->isTemporary(), 'a migrated user must not be forced to change the password');
        self::assertSame('secret', $reset->getValue());
    }

    public function testCreateRefusesAProfileForAnotherRealm(): void
    {
        $http = new TestKeycloakHttpClient();
        $mapper = new ServiceTestMapper($this->profile('other'), $this->login(), realm: 'master');

        $this->expectRefusal('Mapper realm mismatch during createUser. Expected "master", got "other".');
        try {
            $this->service($http, $mapper)->createUser(
                new ServiceTestUser(self::KEYCLOAK_ID),
                new PasswordDto(plainPassword: 'x'),
            );
        } finally {
            self::assertSame([], $http->getCalls());
        }
    }

    /**
     * @return iterable<string, array{UpdateUserDto, string}>
     */
    public static function updatesThatDisagree(): iterable
    {
        $profile = new UpdateUserProfileDto(username: 'user@example.com');

        yield 'another realm' => [
            new UpdateUserDto(realm: 'other', profile: $profile, localUserId: 1),
            'Mapper realm mismatch during updateUser. Expected "master", got "other".',
        ];
        yield 'another local user' => [
            new UpdateUserDto(realm: 'master', profile: $profile, localUserId: 2),
            'Mapper local user id mismatch during updateUser. Expected "1", got "2".',
        ];
        yield 'another Keycloak user' => [
            new UpdateUserDto(
                realm: 'master',
                profile: $profile,
                userId: Uuid::fromString(self::OTHER_KEYCLOAK_ID),
                localUserId: 1,
            ),
            sprintf(
                'Mapper Keycloak user id mismatch during updateUser. Expected "%s", got "%s".',
                self::KEYCLOAK_ID,
                self::OTHER_KEYCLOAK_ID,
            ),
        ];
    }

    #[DataProvider('updatesThatDisagree')]
    public function testUpdateRefusesAMappedChangeForSomeoneElse(UpdateUserDto $mapped, string $message): void
    {
        $http = new TestKeycloakHttpClient();
        $mapper = new ServiceTestMapper($this->profile('master'), $this->login(), updateUserDto: $mapped);
        $user = new ServiceTestUser(self::KEYCLOAK_ID);

        $this->expectRefusal($message);
        try {
            $this->service($http, $mapper)->updateUser($user, $user);
        } finally {
            self::assertNotContains('updateUser', array_column($http->getCalls(), 'method'));
        }
    }

    public function testUpdateLooksTheUserUpByTheOldKeycloakIdWhenOnlyTheOldVersionKnowsIt(): void
    {
        $http = new TestKeycloakHttpClient();
        $http->queueResult('updateUser', null);
        $http->queueResult('getUserById', $this->keycloakUser());
        $http->queueResult('getRoles', []);
        $http->queueResult('getUserById', $this->keycloakUser());
        $mapper = new ServiceTestMapper($this->profile('master'), $this->login());

        $this->service($http, $mapper)->updateUser(
            new ServiceTestUser(self::KEYCLOAK_ID),
            new ServiceTestUser(keycloakId: null),
        );

        $update = $this->argument($http, 'updateUser');
        self::assertInstanceOf(UpdateUserDto::class, $update);
        self::assertSame(self::KEYCLOAK_ID, $update->getUserId()?->toString());
        self::assertNotContains(
            'getUsers',
            array_column($http->getCalls(), 'method'),
            'the known Keycloak id is used, not a search by attribute',
        );
    }

    /**
     * @return iterable<string, array{DeleteUserDto, string}>
     */
    public static function deletionsThatDisagree(): iterable
    {
        $keycloakId = Uuid::fromString(self::KEYCLOAK_ID);

        yield 'another realm' => [
            new DeleteUserDto(realm: 'other', userId: $keycloakId, localUserId: 1),
            'Mapper realm mismatch during deleteUser. Expected "master", got "other".',
        ];
        yield 'another local user' => [
            new DeleteUserDto(realm: 'master', userId: $keycloakId, localUserId: 2),
            'Mapper local user id mismatch during deleteUser. Expected "1", got "2".',
        ];
        yield 'no local user' => [
            new DeleteUserDto(realm: 'master', userId: $keycloakId, localUserId: null),
            'Mapper local user id is missing during deleteUser.',
        ];
        yield 'another Keycloak user' => [
            new DeleteUserDto(realm: 'master', userId: Uuid::fromString(self::OTHER_KEYCLOAK_ID), localUserId: 1),
            sprintf(
                'Mapper Keycloak user id mismatch during deleteUser. Expected "%s", got "%s".',
                self::KEYCLOAK_ID,
                self::OTHER_KEYCLOAK_ID,
            ),
        ];
    }

    #[DataProvider('deletionsThatDisagree')]
    public function testDeleteRefusesAMappedDeletionForSomeoneElse(DeleteUserDto $mapped, string $message): void
    {
        $http = new TestKeycloakHttpClient();
        $mapper = new ServiceTestMapper($this->profile('master'), $this->login(), deleteUserDto: $mapped);

        $this->expectRefusal($message);
        try {
            $this->service($http, $mapper)->deleteUser(new ServiceTestUser(self::KEYCLOAK_ID));
        } finally {
            self::assertSame([], $http->getCalls());
        }
    }

    private function expectRefusal(string $message): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs($message);
    }

    private function argument(TestKeycloakHttpClient $http, string $method): mixed
    {
        foreach ($http->getCalls() as $call) {
            if ($call['method'] === $method) {
                return $call['args'][0] ?? null;
            }
        }

        self::fail($method . ' was not called');
    }

    private function service(TestKeycloakHttpClient $http, ServiceTestMapper $mapper): KeycloakServiceInterface
    {
        return new KeycloakServiceFactory()->create(httpClient: $http, mappers: [$mapper]);
    }

    private function keycloakUser(): KeycloakUser
    {
        return KeycloakUser::fromArray([
            'id' => self::KEYCLOAK_ID,
            'username' => 'user@example.com',
            'createdTimestamp' => 1_700_000_000_000,
        ]);
    }

    private function profile(string $realm): CreateUserProfileDto
    {
        return new CreateUserProfileDto(
            username: 'user@example.com',
            email: 'user@example.com',
            emailVerified: true,
            enabled: true,
            firstName: 'User',
            lastName: 'Example',
            realm: $realm,
        );
    }

    private function login(): OidcTokenRequestDto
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
}
