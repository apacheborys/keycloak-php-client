<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Tests\Http;

use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\AttributeDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\UserProfileDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\UserProfileGroupDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\ClientScope\CreateClientScopeDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\ClientScope\CreateClientScopeProtocolMapperDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\ClientScope\DeleteClientScopeProtocolMapperDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\ClientScope\GetClientScopeByIdDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\ClientScope\GetClientScopeProtocolMappersDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\ClientScope\GetClientScopesDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\ClientScope\UpdateClientScopeProtocolMapperDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Oidc\OidcTokenRequestDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\CreateUserProfileGroupDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\DeleteUserProfileGroupDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\GetUserProfileDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\UpdateUserProfileGroupDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Role\CreateRoleDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Role\GetRolesDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\GetUserByIdDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\GetUserCredentialsDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\SearchUsersDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\SetUserPasswordDto;
use Apacheborys\KeycloakPhpClient\DTO\Response\Oidc\OidcTokenResponseDto;
use Apacheborys\KeycloakPhpClient\DTO\Response\Oidc\OpenIdConfigurationDto;
use Apacheborys\KeycloakPhpClient\DTO\Response\Realm\ClientScopeDto;
use Apacheborys\KeycloakPhpClient\DTO\Response\Realm\ClientScopesProtocolMapperDto;
use Apacheborys\KeycloakPhpClient\DTO\RoleDto;
use Apacheborys\KeycloakPhpClient\Entity\JsonWebToken;
use Apacheborys\KeycloakPhpClient\Entity\KeycloakUser;
use Apacheborys\KeycloakPhpClient\Entity\KeycloakUserCredential;
use Apacheborys\KeycloakPhpClient\Http\ClientScopeManagementHttpClientInterface;
use Apacheborys\KeycloakPhpClient\Http\KeycloakHttpClient;
use Apacheborys\KeycloakPhpClient\Http\OidcInteractionHttpClientInterface;
use Apacheborys\KeycloakPhpClient\Http\RoleManagementHttpClientInterface;
use Apacheborys\KeycloakPhpClient\Http\UserManagementHttpClientInterface;
use Apacheborys\KeycloakPhpClient\Http\UserProfileManagementHttpClientInterface;
use Apacheborys\KeycloakPhpClient\Tests\Support\JwtTestFactory;
use Apacheborys\KeycloakPhpClient\ValueObject\OidcGrantType;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;

final class KeycloakHttpClientFacadeTest extends TestCase
{
    public function testGetUsersDelegatesToUserManagement(): void
    {
        $dto = new SearchUsersDto(realm: 'master', username: 'user@example.com');
        $expectedUser = KeycloakUser::fromArray(
            [
                'id' => '92a372d5-c338-4e77-a1b3-08771241036e',
                'username' => 'user@example.com',
                'createdTimestamp' => 1_700_000_000_000,
            ],
        );

        $userManagement = $this->createMock(UserManagementHttpClientInterface::class);
        $userManagement
            ->expects(self::once())
            ->method('getUsers')
            ->with($dto)
            ->willReturn([$expectedUser]);

        $client = $this->createClient(
            userManagement: $userManagement,
        );

        self::assertSame([$expectedUser], $client->getUsers($dto));
    }

    public function testGetUserByIdDelegatesToUserManagement(): void
    {
        $dto = new GetUserByIdDto(
            realm: 'master',
            userId: Uuid::fromString('92a372d5-c338-4e77-a1b3-08771241036e'),
        );
        $expectedUser = KeycloakUser::fromArray(
            [
                'id' => '92a372d5-c338-4e77-a1b3-08771241036e',
                'username' => 'user@example.com',
                'createdTimestamp' => 1_700_000_000_000,
            ],
        );

        $userManagement = $this->createMock(UserManagementHttpClientInterface::class);
        $userManagement
            ->expects(self::once())
            ->method('getUserById')
            ->with($dto)
            ->willReturn($expectedUser);

        $client = $this->createClient(
            userManagement: $userManagement,
        );

        self::assertSame($expectedUser, $client->getUserById($dto));
    }

    public function testPasswordAndCredentialMethodsDelegateToUserManagement(): void
    {
        $userId = Uuid::fromString('92a372d5-c338-4e77-a1b3-08771241036e');
        $setPassword = new SetUserPasswordDto(realm: 'demo', userId: $userId, password: 'New-password-2026');
        $getCredentials = new GetUserCredentialsDto(realm: 'demo', userId: $userId);
        $credentials = [new KeycloakUserCredential(id: 'c1', type: 'password', algorithm: 'argon2', createdDate: null)];

        $userManagement = $this->createMock(UserManagementHttpClientInterface::class);
        $userManagement->expects(self::once())->method('setPassword')->with($setPassword);
        $userManagement
            ->expects(self::once())
            ->method('getUserCredentials')
            ->with($getCredentials)
            ->willReturn($credentials);

        $client = $this->createClient(userManagement: $userManagement);
        $client->setPassword($setPassword);

        self::assertSame($credentials, $client->getUserCredentials($getCredentials));
    }

    public function testGetRolesDelegatesToRoleManagement(): void
    {
        $dto = new GetRolesDto(realm: 'master');
        $roleManagement = $this->createMock(RoleManagementHttpClientInterface::class);
        $roleManagement
            ->expects(self::once())
            ->method('getRoles')
            ->with($dto)
            ->willReturn([]);

        $client = $this->createClient(
            roleManagement: $roleManagement,
        );

        self::assertSame([], $client->getRoles($dto));
    }

    public function testCreateRoleDelegatesToRoleManagement(): void
    {
        $dto = new CreateRoleDto(
            realm: 'master',
            role: new RoleDto(name: 'test-role'),
        );
        $roleManagement = $this->createMock(RoleManagementHttpClientInterface::class);
        $roleManagement
            ->expects(self::once())
            ->method('createRole')
            ->with($dto);

        $client = $this->createClient(
            roleManagement: $roleManagement,
        );
        $client->createRole($dto);
    }

    public function testClientScopeMethodsDelegateToClientScopeManagement(): void
    {
        $getDto = new GetClientScopesDto(realm: 'master');
        $getByIdDto = new GetClientScopeByIdDto(
            realm: 'master',
            clientScopeId: Uuid::fromString('39c0fcbc-db18-4236-8cae-2c074d730f4b'),
        );
        $getProtocolMappersDto = new GetClientScopeProtocolMappersDto(
            realm: 'master',
            clientScopeId: Uuid::fromString('39c0fcbc-db18-4236-8cae-2c074d730f4b'),
        );
        $createDto = new CreateClientScopeDto(
            realm: 'master',
            clientScope: new ClientScopeDto(
                name: 'test-client-scope',
                protocol: 'openid-connect',
            ),
        );
        $createMapperDto = new CreateClientScopeProtocolMapperDto(
            realm: 'master',
            clientScopeId: Uuid::fromString('39c0fcbc-db18-4236-8cae-2c074d730f4b'),
            protocolMapper: new ClientScopesProtocolMapperDto(
                name: 'External user id attribute',
                protocol: 'openid-connect',
                protocolMapper: 'oidc-usermodel-attribute-mapper',
                config: [
                    'claim.name' => 'external_user_id',
                    'user.attribute' => 'external-user-id',
                    'jsonType.label' => 'String',
                ],
            ),
        );
        $updateMapperDto = new UpdateClientScopeProtocolMapperDto(
            realm: 'master',
            clientScopeId: Uuid::fromString('39c0fcbc-db18-4236-8cae-2c074d730f4b'),
            protocolMapperId: Uuid::fromString('3b1caa7b-dad7-4f43-9127-15969f303fe8'),
            protocolMapper: new ClientScopesProtocolMapperDto(
                id: Uuid::fromString('3b1caa7b-dad7-4f43-9127-15969f303fe8'),
                name: 'External user id attribute',
                protocol: 'openid-connect',
                protocolMapper: 'oidc-usermodel-attribute-mapper',
            ),
        );
        $deleteMapperDto = new DeleteClientScopeProtocolMapperDto(
            realm: 'master',
            clientScopeId: Uuid::fromString('39c0fcbc-db18-4236-8cae-2c074d730f4b'),
            protocolMapperId: Uuid::fromString('d4e57d40-32a6-4c24-9ae1-b704d5ed882f'),
        );
        $expectedById = new ClientScopeDto(
            id: Uuid::fromString('39c0fcbc-db18-4236-8cae-2c074d730f4b'),
            name: 'backend-dedicated',
            protocol: 'openid-connect',
        );
        $expected = [
            new ClientScopeDto(
                name: 'backend-dedicated',
                protocol: 'openid-connect',
            ),
        ];
        $expectedProtocolMappers = [
            new ClientScopesProtocolMapperDto(
                name: 'External user id attribute',
                protocol: 'openid-connect',
                protocolMapper: 'oidc-usermodel-attribute-mapper',
                config: [
                    'user.attribute' => 'external-user-id',
                ],
            ),
        ];

        $clientScopeManagement = $this->createMock(ClientScopeManagementHttpClientInterface::class);
        $clientScopeManagement
            ->expects(self::once())
            ->method('getClientScopes')
            ->with($getDto)
            ->willReturn($expected);
        $clientScopeManagement
            ->expects(self::once())
            ->method('createClientScope')
            ->with($createDto);
        $clientScopeManagement
            ->expects(self::once())
            ->method('createClientScopeProtocolMapper')
            ->with($createMapperDto);
        $clientScopeManagement
            ->expects(self::once())
            ->method('updateClientScopeProtocolMapper')
            ->with($updateMapperDto);
        $clientScopeManagement
            ->expects(self::once())
            ->method('deleteClientScopeProtocolMapper')
            ->with($deleteMapperDto);
        $clientScopeManagement
            ->expects(self::once())
            ->method('getClientScopeById')
            ->with($getByIdDto)
            ->willReturn($expectedById);
        $clientScopeManagement
            ->expects(self::once())
            ->method('getClientScopeProtocolMappers')
            ->with($getProtocolMappersDto)
            ->willReturn($expectedProtocolMappers);

        $client = $this->createClient(
            clientScopeManagement: $clientScopeManagement,
        );

        self::assertSame($expected, $client->getClientScopes($getDto));
        self::assertSame($expectedById, $client->getClientScopeById($getByIdDto));
        self::assertSame($expectedProtocolMappers, $client->getClientScopeProtocolMappers($getProtocolMappersDto));
        $client->createClientScope($createDto);
        $client->createClientScopeProtocolMapper($createMapperDto);
        $client->updateClientScopeProtocolMapper($updateMapperDto);
        $client->deleteClientScopeProtocolMapper($deleteMapperDto);
    }

    public function testGetOpenIdConfigurationDelegatesToOidcInteraction(): void
    {
        $expected = new OpenIdConfigurationDto(
            issuer: 'http://localhost:8080/realms/master',
            jwksUri: 'http://localhost:8080/realms/master/protocol/openid-connect/certs',
        );

        $oidcInteraction = $this->createMock(OidcInteractionHttpClientInterface::class);
        $oidcInteraction
            ->expects(self::once())
            ->method('getOpenIdConfiguration')
            ->with('master')
            ->willReturn($expected);

        $client = $this->createClient(
            oidcInteraction: $oidcInteraction,
        );

        self::assertSame($expected, $client->getOpenIdConfiguration('master'));
    }

    public function testGetUserProfileDelegatesToUserProfileManagement(): void
    {
        $dto = new GetUserProfileDto(realm: 'master');
        $expected = new UserProfileDto(
            attributes: [
                new AttributeDto(name: 'external-user-id'),
            ],
            groups: [
                new UserProfileGroupDto(name: 'user-metadata'),
            ],
        );

        $userProfileManagement = $this->createMock(UserProfileManagementHttpClientInterface::class);
        $userProfileManagement
            ->expects(self::once())
            ->method('getUserProfile')
            ->with($dto)
            ->willReturn($expected);

        $client = $this->createClient(
            userProfileManagement: $userProfileManagement,
        );

        self::assertSame($expected, $client->getUserProfile($dto));
    }

    public function testUserProfileGroupOperationsDelegateToTheUserProfileClient(): void
    {
        $group = new UserProfileGroupDto(name: 'company');
        $expected = new UserProfileDto(groups: [$group]);

        $createDto = new CreateUserProfileGroupDto(realm: 'master', group: $group);
        $updateDto = new UpdateUserProfileGroupDto(realm: 'master', group: $group);
        $deleteDto = new DeleteUserProfileGroupDto(realm: 'master', groupName: 'company');

        $userProfileManagement = $this->createMock(UserProfileManagementHttpClientInterface::class);
        $userProfileManagement->expects(self::once())->method('createUserProfileGroup')
            ->with($createDto)->willReturn($expected);
        $userProfileManagement->expects(self::once())->method('updateUserProfileGroup')
            ->with($updateDto)->willReturn($expected);
        $userProfileManagement->expects(self::once())->method('deleteUserProfileGroup')
            ->with($deleteDto)->willReturn($expected);

        $client = $this->createClient(userProfileManagement: $userProfileManagement);

        self::assertSame($expected, $client->createUserProfileGroup($createDto));
        self::assertSame($expected, $client->updateUserProfileGroup($updateDto));
        self::assertSame($expected, $client->deleteUserProfileGroup($deleteDto));
    }

    public function testRequestOidcTokenDelegatesToOidcInteractionRequestToken(): void
    {
        $dto = new OidcTokenRequestDto(
            realm: 'master',
            clientId: 'backend',
            clientSecret: 'secret',
            username: 'user@example.com',
            password: 'password',
            grantType: OidcGrantType::PASSWORD,
        );
        $expected = new OidcTokenResponseDto(
            accessToken: JsonWebToken::fromRawToken(JwtTestFactory::buildJwtToken()),
            expiresIn: 3600,
            refreshExpiresIn: 0,
            tokenType: 'Bearer',
            nonBeforePolicy: 0,
            scope: 'email profile',
        );

        $oidcInteraction = $this->createMock(OidcInteractionHttpClientInterface::class);
        $oidcInteraction
            ->expects(self::once())
            ->method('requestToken')
            ->with($dto)
            ->willReturn($expected);

        $client = $this->createClient(
            oidcInteraction: $oidcInteraction,
        );

        self::assertSame($expected, $client->requestOidcToken($dto));
    }

    public function testRequestOidcTokenAcceptsRefreshTokenRequest(): void
    {
        $dto = OidcTokenRequestDto::forRefreshToken(
            realm: 'master',
            clientId: 'backend',
            clientSecret: 'secret',
            refreshToken: 'refresh-token',
        );
        $expected = new OidcTokenResponseDto(
            accessToken: JsonWebToken::fromRawToken(JwtTestFactory::buildJwtToken()),
            expiresIn: 3600,
            refreshExpiresIn: 0,
            tokenType: 'Bearer',
            nonBeforePolicy: 0,
            scope: 'email profile',
        );

        $oidcInteraction = $this->createMock(OidcInteractionHttpClientInterface::class);
        $oidcInteraction
            ->expects(self::once())
            ->method('requestToken')
            ->with($dto)
            ->willReturn($expected);

        $client = $this->createClient(
            oidcInteraction: $oidcInteraction,
        );

        self::assertSame($expected, $client->requestOidcToken($dto));
    }

    private function createClient(
        ?UserManagementHttpClientInterface $userManagement = null,
        ?RoleManagementHttpClientInterface $roleManagement = null,
        ?ClientScopeManagementHttpClientInterface $clientScopeManagement = null,
        ?UserProfileManagementHttpClientInterface $userProfileManagement = null,
        ?OidcInteractionHttpClientInterface $oidcInteraction = null,
    ): KeycloakHttpClient {
        return new KeycloakHttpClient(
            userManagement: $userManagement ?? self::createStub(UserManagementHttpClientInterface::class),
            roleManagement: $roleManagement ?? self::createStub(RoleManagementHttpClientInterface::class),
            clientScopeManagement: $clientScopeManagement
                ?? self::createStub(ClientScopeManagementHttpClientInterface::class),
            userProfileManagement: $userProfileManagement
                ?? self::createStub(UserProfileManagementHttpClientInterface::class),
            oidcInteraction: $oidcInteraction ?? self::createStub(OidcInteractionHttpClientInterface::class),
        );
    }
}
