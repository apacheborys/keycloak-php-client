<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Tests\Service;

use Apacheborys\KeycloakPhpClient\DTO\Request\ClientScope\CreateClientScopeProtocolMapperDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\CreateUserProfileAttributeDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\EnsureUserIdentifierAttributeDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\UpdateUserProfileAttributeDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\ClientScope\UpdateClientScopeProtocolMapperDto;
use Apacheborys\KeycloakPhpClient\DTO\Response\Realm\ClientScopeDto;
use Apacheborys\KeycloakPhpClient\DTO\Response\Realm\ClientScopesProtocolMapperDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\AttributeDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\AttributeRequiredDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\AttributeValidatorsDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\LengthValidatorDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\PatternValidatorDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\UserProfileDto;
use Apacheborys\KeycloakPhpClient\Http\Test\TestKeycloakHttpClient;
use Apacheborys\KeycloakPhpClient\Service\KeycloakUserIdentifierAttributeService;
use Apacheborys\KeycloakPhpClient\ValueObject\AttributeRequirement;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;

final class KeycloakUserIdentifierAttributeServiceTest extends TestCase
{
    /**
     * What Keycloak stores for an identifier attribute this library created: administrators edit it,
     * users only see it. Fixtures of existing attributes use it so that tests about other fields are
     * not affected by the edit-permission reconciliation.
     */
    private const array REALISTIC_PERMISSIONS = ['view' => ['admin', 'user'], 'edit' => ['admin']];

    public function testEnsureUserIdentifierAttributeThrowsWhenMissingAndAutoCreateDisabled(): void
    {
        $httpClient = new TestKeycloakHttpClient();
        $service = $this->createService(httpClient: $httpClient);

        $httpClient->queueResult('getUserProfile', new UserProfileDto());

        try {
            $service->ensureUserIdentifierAttribute(
                realm: 'master',
                dto: new EnsureUserIdentifierAttributeDto(
                    attributeName: 'external-user-id',
                    displayName: 'External user id',
                    createIfMissing: false,
                    exposeInJwt: false,
                ),
            );
            self::fail('Expected LogicException was not thrown.');
        } catch (LogicException $exception) {
            self::assertStringContainsString('external-user-id', $exception->getMessage());
        }

        self::assertSame(
            ['getUserProfile'],
            array_map(static fn (array $call): string => $call['method'], $httpClient->getCalls()),
        );
    }

    public function testEnsureUserIdentifierAttributeCreatesMissingAttributeWhenAllowed(): void
    {
        $httpClient = new TestKeycloakHttpClient();
        $service = $this->createService(httpClient: $httpClient);

        $httpClient->queueResult('getUserProfile', new UserProfileDto());
        $httpClient->queueResult(
            'createUserProfileAttribute',
            new UserProfileDto(
                attributes: [
                    new AttributeDto(
                        name: 'external-user-id',
                        displayName: 'External user id',
                    ),
                ],
            ),
        );

        $service->ensureUserIdentifierAttribute(
            realm: 'master',
            dto: new EnsureUserIdentifierAttributeDto(
                attributeName: 'external-user-id',
                displayName: 'External user id',
                createIfMissing: true,
                exposeInJwt: false,
            ),
        );

        self::assertSame(
            ['getUserProfile', 'createUserProfileAttribute'],
            array_map(static fn (array $call): string => $call['method'], $httpClient->getCalls()),
        );

        /** @var CreateUserProfileAttributeDto $createAttributeDto */
        $createAttributeDto = $httpClient->getCalls()[1]['args'][0];
        self::assertSame('master', $createAttributeDto->getRealm());
        self::assertSame('external-user-id', $createAttributeDto->getAttribute()->getName());
        self::assertSame('External user id', $createAttributeDto->getAttribute()->getDisplayName());
        self::assertNull(
            $createAttributeDto->getAttribute()->getRequired(),
            'FF-1 (ADR 0003): without a declared requirement the attribute is created optional,'
            . ' or Keycloak blocks the login of every user who has no value yet.',
        );
        self::assertSame(
            ['view' => ['admin', 'user'], 'edit' => ['admin']],
            $createAttributeDto->getAttribute()->getPermissions(),
            'Only administrators may edit the identifier attribute: it decides which local user a token belongs to.',
        );
    }

    public function testEnsureUserIdentifierAttributeCreatesProtocolMapperWhenExposeEnabled(): void
    {
        $httpClient = new TestKeycloakHttpClient();
        $service = $this->createService(httpClient: $httpClient);

        $clientScope = new ClientScopeDto(
            id: Uuid::fromString('39c0fcbc-db18-4236-8cae-2c074d730f4b'),
            name: 'profile',
            protocol: 'openid-connect',
            protocolMappers: [],
        );

        $httpClient->queueResult(
            'getUserProfile',
            new UserProfileDto(
                attributes: [
                    new AttributeDto(
                        name: 'external-user-id',
                        permissions: self::REALISTIC_PERMISSIONS,
                        displayName: 'External user id',
                    ),
                ],
            ),
        );
        $httpClient->queueResult('getClientScopes', [$clientScope]);
        $httpClient->queueResult('getClientScopeProtocolMappers', []);
        $httpClient->queueResult('createClientScopeProtocolMapper', null);

        $service->ensureUserIdentifierAttribute(
            realm: 'master',
            dto: new EnsureUserIdentifierAttributeDto(
                attributeName: 'external-user-id',
                displayName: 'External user id',
                createIfMissing: false,
                exposeInJwt: true,
            ),
        );

        self::assertSame(
            ['getUserProfile', 'getClientScopes', 'getClientScopeProtocolMappers', 'createClientScopeProtocolMapper'],
            array_map(static fn (array $call): string => $call['method'], $httpClient->getCalls()),
        );

        /** @var CreateClientScopeProtocolMapperDto $createMapperDto */
        $createMapperDto = $httpClient->getCalls()[3]['args'][0];
        self::assertSame('master', $createMapperDto->getRealm());
        self::assertSame('external-user-id', $createMapperDto->getProtocolMapper()->getConfig()->get('user.attribute'));
        self::assertSame('external_user_id', $createMapperDto->getProtocolMapper()->getConfig()->get('claim.name'));
    }

    public function testEnsureUserIdentifierAttributeUpdatesProtocolMapperWhenAlreadyExists(): void
    {
        $httpClient = new TestKeycloakHttpClient();
        $service = $this->createService(httpClient: $httpClient);

        $existingMapper = new ClientScopesProtocolMapperDto(
            id: Uuid::fromString('d4e57d40-32a6-4c24-9ae1-b704d5ed882f'),
            name: 'External user id attribute',
            protocol: 'openid-connect',
            protocolMapper: 'oidc-usermodel-attribute-mapper',
            consentRequired: false,
            config: [
                'user.attribute' => 'external-user-id',
                'claim.name' => 'external_user_id',
            ],
        );
        $clientScope = new ClientScopeDto(
            id: Uuid::fromString('39c0fcbc-db18-4236-8cae-2c074d730f4b'),
            name: 'profile',
            protocol: 'openid-connect',
            protocolMappers: [$existingMapper],
        );

        $httpClient->queueResult(
            'getUserProfile',
            new UserProfileDto(
                attributes: [
                    new AttributeDto(
                        name: 'external-user-id',
                        permissions: self::REALISTIC_PERMISSIONS,
                        displayName: 'External user id',
                    ),
                ],
            ),
        );
        $httpClient->queueResult('getClientScopes', [$clientScope]);
        $httpClient->queueResult('getClientScopeProtocolMappers', [$existingMapper]);
        $httpClient->queueResult('updateClientScopeProtocolMapper', null);

        $service->ensureUserIdentifierAttribute(
            realm: 'master',
            dto: new EnsureUserIdentifierAttributeDto(
                attributeName: 'external-user-id',
                displayName: 'External user id',
                createIfMissing: false,
                exposeInJwt: true,
                jwtClaimName: 'external_user_id_custom',
            ),
        );

        self::assertSame(
            ['getUserProfile', 'getClientScopes', 'getClientScopeProtocolMappers', 'updateClientScopeProtocolMapper'],
            array_map(static fn (array $call): string => $call['method'], $httpClient->getCalls()),
        );

        /** @var UpdateClientScopeProtocolMapperDto $updateMapperDto */
        $updateMapperDto = $httpClient->getCalls()[3]['args'][0];
        self::assertSame(
            'd4e57d40-32a6-4c24-9ae1-b704d5ed882f',
            $updateMapperDto->getProtocolMapperId()->toString(),
        );
        self::assertSame(
            'external_user_id_custom',
            $updateMapperDto->getProtocolMapper()->getConfig()->get('claim.name'),
        );
    }

    public function testEnsureUserIdentifierAttributeUsesDedicatedMapperRead(): void
    {
        $httpClient = new TestKeycloakHttpClient();
        $service = $this->createService(httpClient: $httpClient);

        $existingMapper = new ClientScopesProtocolMapperDto(
            id: Uuid::fromString('d4e57d40-32a6-4c24-9ae1-b704d5ed882f'),
            name: 'External user id attribute',
            protocol: 'openid-connect',
            protocolMapper: 'oidc-usermodel-attribute-mapper',
            consentRequired: false,
            config: [
                'user.attribute' => 'external-user-id',
                'claim.name' => 'external_user_id',
            ],
        );
        $clientScope = new ClientScopeDto(
            id: Uuid::fromString('39c0fcbc-db18-4236-8cae-2c074d730f4b'),
            name: 'profile',
            protocol: 'openid-connect',
            protocolMappers: [],
        );

        $httpClient->queueResult(
            'getUserProfile',
            new UserProfileDto(
                attributes: [
                    new AttributeDto(
                        name: 'external-user-id',
                        permissions: self::REALISTIC_PERMISSIONS,
                        displayName: 'External user id',
                    ),
                ],
            ),
        );
        $httpClient->queueResult('getClientScopes', [$clientScope]);
        $httpClient->queueResult('getClientScopeProtocolMappers', [$existingMapper]);
        $httpClient->queueResult('updateClientScopeProtocolMapper', null);

        $service->ensureUserIdentifierAttribute(
            realm: 'master',
            dto: new EnsureUserIdentifierAttributeDto(
                attributeName: 'external-user-id',
                displayName: 'External user id',
                createIfMissing: false,
                exposeInJwt: true,
            ),
        );

        self::assertSame(
            ['getUserProfile', 'getClientScopes', 'getClientScopeProtocolMappers', 'updateClientScopeProtocolMapper'],
            array_map(static fn (array $call): string => $call['method'], $httpClient->getCalls()),
        );
    }

    public function testEnsureUserIdentifierAttributeThrowsWhenClientScopeIsMissing(): void
    {
        $httpClient = new TestKeycloakHttpClient();
        $service = $this->createService(httpClient: $httpClient);

        $httpClient->queueResult(
            'getUserProfile',
            new UserProfileDto(
                attributes: [
                    new AttributeDto(
                        name: 'external-user-id',
                        permissions: self::REALISTIC_PERMISSIONS,
                        displayName: 'External user id',
                    ),
                ],
            ),
        );
        $httpClient->queueResult('getClientScopes', []);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('Client scope "profile" was not found');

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

    public function testDeclaredValidatorsAreWrittenWhenTheAttributeIsCreated(): void
    {
        $httpClient = new TestKeycloakHttpClient();
        $service = $this->createService(httpClient: $httpClient);

        $httpClient->queueResult('getUserProfile', new UserProfileDto());
        $httpClient->queueResult('createUserProfileAttribute', new UserProfileDto());

        $service->ensureUserIdentifierAttribute(
            realm: 'master',
            dto: new EnsureUserIdentifierAttributeDto(
                attributeName: 'external-user-id',
                displayName: 'External user id',
                createIfMissing: true,
                validators: new AttributeValidatorsDto([
                    new LengthValidatorDto(min: 3, max: 64),
                    new PatternValidatorDto(pattern: '^[a-z0-9-]+$', errorMessage: 'invalid-external-user-id'),
                ]),
            ),
        );

        /** @var CreateUserProfileAttributeDto $createDto */
        $createDto = $httpClient->getCalls()[1]['args'][0];
        self::assertSame(
            [
                'length' => ['min' => 3, 'max' => 64],
                'pattern' => ['pattern' => '^[a-z0-9-]+$', 'error-message' => 'invalid-external-user-id'],
            ],
            $createDto->getAttribute()->getValidations(),
        );
    }

    public function testDeclaredValidatorsAreAppliedToAnExistingAttributeWithoutDroppingRealmOnes(): void
    {
        $httpClient = new TestKeycloakHttpClient();
        $service = $this->createService(httpClient: $httpClient);

        // The attribute already exists and somebody configured validators for it in Keycloak.
        $httpClient->queueResult(
            'getUserProfile',
            new UserProfileDto(
                attributes: [
                    AttributeDto::fromArray([
                        'name' => 'external-user-id',
                        'permissions' => self::REALISTIC_PERMISSIONS,
                        'displayName' => 'External user id',
                        'validations' => [
                            'length' => ['min' => 1],
                            'up-username-not-idn-homograph' => [],
                            'custom-validator' => ['flag' => true],
                        ],
                    ]),
                ],
            ),
        );
        $httpClient->queueResult('updateUserProfileAttribute', new UserProfileDto());

        $service->ensureUserIdentifierAttribute(
            realm: 'master',
            dto: new EnsureUserIdentifierAttributeDto(
                attributeName: 'external-user-id',
                displayName: 'External user id',
                createIfMissing: false,
                validators: new AttributeValidatorsDto([new LengthValidatorDto(min: 3, max: 64)]),
            ),
        );

        self::assertSame(
            ['getUserProfile', 'updateUserProfileAttribute'],
            array_map(static fn (array $call): string => $call['method'], $httpClient->getCalls()),
        );

        /** @var UpdateUserProfileAttributeDto $updateDto */
        $updateDto = $httpClient->getCalls()[1]['args'][0];
        self::assertSame(
            [
                'length' => ['min' => 3, 'max' => 64],
                'up-username-not-idn-homograph' => [],
                'custom-validator' => ['flag' => true],
            ],
            $updateDto->getAttribute()->getValidations(),
        );
    }

    public function testNothingIsWrittenWhenTheExistingAttributeAlreadyMatchesTheDeclaration(): void
    {
        $httpClient = new TestKeycloakHttpClient();
        $service = $this->createService(httpClient: $httpClient);

        $httpClient->queueResult(
            'getUserProfile',
            new UserProfileDto(
                attributes: [
                    AttributeDto::fromArray([
                        'name' => 'external-user-id',
                        'permissions' => self::REALISTIC_PERMISSIONS,
                        'validations' => ['length' => ['min' => 3, 'max' => 64]],
                    ]),
                ],
            ),
        );

        $service->ensureUserIdentifierAttribute(
            realm: 'master',
            dto: new EnsureUserIdentifierAttributeDto(
                attributeName: 'external-user-id',
                displayName: 'External user id',
                createIfMissing: false,
                validators: new AttributeValidatorsDto([new LengthValidatorDto(min: 3, max: 64)]),
            ),
        );

        self::assertSame(
            ['getUserProfile'],
            array_map(static fn (array $call): string => $call['method'], $httpClient->getCalls()),
        );
    }

    public function testExistingAttributeIsNotTouchedWhenNoValidatorsAreDeclared(): void
    {
        $httpClient = new TestKeycloakHttpClient();
        $service = $this->createService(httpClient: $httpClient);

        $httpClient->queueResult(
            'getUserProfile',
            new UserProfileDto(
                attributes: [
                    AttributeDto::fromArray([
                        'name' => 'external-user-id',
                        'permissions' => self::REALISTIC_PERMISSIONS,
                        'validations' => ['length' => ['min' => 3]],
                    ]),
                ],
            ),
        );

        $service->ensureUserIdentifierAttribute(
            realm: 'master',
            dto: new EnsureUserIdentifierAttributeDto(
                attributeName: 'external-user-id',
                displayName: 'External user id',
                createIfMissing: false,
            ),
        );

        self::assertSame(
            ['getUserProfile'],
            array_map(static fn (array $call): string => $call['method'], $httpClient->getCalls()),
        );
    }

    /**
     * @return iterable<string, array{AttributeRequirement, array<string, mixed>|null}>
     */
    public static function declaredRequirementOnCreate(): iterable
    {
        yield 'optional' => [AttributeRequirement::optional(), null];
        yield 'required for admin' => [
            AttributeRequirement::required(new AttributeRequiredDto(roles: ['admin'])),
            ['roles' => ['admin']],
        ];
        yield 'always required' => [AttributeRequirement::required(new AttributeRequiredDto()), []];
    }

    /**
     * @param array<string, mixed>|null $expectedRequired
     */
    #[DataProvider('declaredRequirementOnCreate')]
    public function testCreatedAttributeCarriesExactlyTheDeclaredRequirement(
        AttributeRequirement $requirement,
        ?array $expectedRequired,
    ): void {
        $httpClient = new TestKeycloakHttpClient();
        $httpClient->queueResult('getUserProfile', new UserProfileDto());
        $httpClient->queueResult('createUserProfileAttribute', new UserProfileDto());

        $this->createService(httpClient: $httpClient)->ensureUserIdentifierAttribute(
            realm: 'master',
            dto: new EnsureUserIdentifierAttributeDto(
                attributeName: 'external-user-id',
                displayName: 'External user id',
                createIfMissing: true,
                requirement: $requirement,
            ),
        );

        /** @var CreateUserProfileAttributeDto $createDto */
        $createDto = $httpClient->getCalls()[1]['args'][0];
        $payload = $createDto->getAttribute()->toArray();
        if ($expectedRequired === null) {
            self::assertArrayNotHasKey('required', $payload);
        } else {
            self::assertSame($expectedRequired, $payload['required']);
        }
    }

    public function testUserEditPermissionIsRemovedFromAnExistingAttributeKeepingOtherEntries(): void
    {
        $httpClient = new TestKeycloakHttpClient();
        $service = $this->createService(httpClient: $httpClient);

        $httpClient->queueResult(
            'getUserProfile',
            new UserProfileDto(
                attributes: [
                    AttributeDto::fromArray([
                        'name' => 'external-user-id',
                        'permissions' => ['view' => ['admin', 'user'], 'edit' => ['admin', 'user', 'custom-role']],
                    ]),
                ],
            ),
        );
        $httpClient->queueResult('updateUserProfileAttribute', new UserProfileDto());

        $service->ensureUserIdentifierAttribute(
            realm: 'master',
            dto: new EnsureUserIdentifierAttributeDto(
                attributeName: 'external-user-id',
                displayName: 'External user id',
                createIfMissing: false,
            ),
        );

        self::assertSame(
            ['getUserProfile', 'updateUserProfileAttribute'],
            array_map(static fn (array $call): string => $call['method'], $httpClient->getCalls()),
        );

        /** @var UpdateUserProfileAttributeDto $updateDto */
        $updateDto = $httpClient->getCalls()[1]['args'][0];
        self::assertSame(
            ['view' => ['admin', 'user'], 'edit' => ['admin', 'custom-role']],
            $updateDto->getAttribute()->getPermissions(),
        );
    }

    public function testValidatorsAndPermissionsAreReconciledInASingleWrite(): void
    {
        $httpClient = new TestKeycloakHttpClient();
        $service = $this->createService(httpClient: $httpClient);

        $httpClient->queueResult(
            'getUserProfile',
            new UserProfileDto(
                attributes: [
                    AttributeDto::fromArray([
                        'name' => 'external-user-id',
                        'permissions' => ['view' => ['admin', 'user'], 'edit' => ['admin', 'user']],
                        'validations' => ['length' => ['min' => 1]],
                    ]),
                ],
            ),
        );
        $httpClient->queueResult('updateUserProfileAttribute', new UserProfileDto());

        $service->ensureUserIdentifierAttribute(
            realm: 'master',
            dto: new EnsureUserIdentifierAttributeDto(
                attributeName: 'external-user-id',
                displayName: 'External user id',
                createIfMissing: false,
                validators: new AttributeValidatorsDto([new LengthValidatorDto(min: 3, max: 64)]),
            ),
        );

        self::assertSame(
            ['getUserProfile', 'updateUserProfileAttribute'],
            array_map(static fn (array $call): string => $call['method'], $httpClient->getCalls()),
        );

        /** @var UpdateUserProfileAttributeDto $updateDto */
        $updateDto = $httpClient->getCalls()[1]['args'][0];
        self::assertSame(['admin'], $updateDto->getAttribute()->getPermissions()['edit']);
        self::assertSame(['length' => ['min' => 3, 'max' => 64]], $updateDto->getAttribute()->getValidations());
    }

    /**
     * The application writes the attribute through the admin API, which Keycloak only allows when
     * "admin" may edit it; taking "user" away must never leave the attribute uneditable for everyone.
     */
    public function testAdministratorsAreGrantedEditWhenTheRealmLetOnlyUsersEditTheAttribute(): void
    {
        $httpClient = new TestKeycloakHttpClient();
        $service = $this->createService(httpClient: $httpClient);

        $httpClient->queueResult(
            'getUserProfile',
            new UserProfileDto(
                attributes: [
                    AttributeDto::fromArray([
                        'name' => 'external-user-id',
                        'permissions' => ['view' => ['user'], 'edit' => ['user']],
                    ]),
                ],
            ),
        );
        $httpClient->queueResult('updateUserProfileAttribute', new UserProfileDto());

        $service->ensureUserIdentifierAttribute(
            realm: 'master',
            dto: new EnsureUserIdentifierAttributeDto(
                attributeName: 'external-user-id',
                displayName: 'External user id',
                createIfMissing: false,
            ),
        );

        /** @var UpdateUserProfileAttributeDto $updateDto */
        $updateDto = $httpClient->getCalls()[1]['args'][0];
        self::assertSame(['view' => ['user'], 'edit' => ['admin']], $updateDto->getAttribute()->getPermissions());
    }

    public function testNothingIsWrittenWhenOnlyAdministratorsCanEditAlready(): void
    {
        $httpClient = new TestKeycloakHttpClient();
        $service = $this->createService(httpClient: $httpClient);

        $httpClient->queueResult(
            'getUserProfile',
            new UserProfileDto(
                attributes: [
                    AttributeDto::fromArray([
                        'name' => 'external-user-id',
                        'permissions' => ['view' => ['admin', 'user'], 'edit' => ['admin']],
                    ]),
                ],
            ),
        );

        $service->ensureUserIdentifierAttribute(
            realm: 'master',
            dto: new EnsureUserIdentifierAttributeDto(
                attributeName: 'external-user-id',
                displayName: 'External user id',
                createIfMissing: false,
            ),
        );

        self::assertSame(
            ['getUserProfile'],
            array_map(static fn (array $call): string => $call['method'], $httpClient->getCalls()),
        );
    }

    private function createService(TestKeycloakHttpClient $httpClient): KeycloakUserIdentifierAttributeService
    {
        return new KeycloakUserIdentifierAttributeService(
            httpClient: $httpClient,
        );
    }

    /**
     * @param array<string, mixed> $existing
     */
    private function ensureOnExisting(
        TestKeycloakHttpClient $httpClient,
        array $existing,
        ?AttributeRequirement $requirement,
        ?AttributeValidatorsDto $validators = null,
    ): void {
        $httpClient->queueResult(
            'getUserProfile',
            new UserProfileDto(attributes: [AttributeDto::fromArray($existing + [
                'name' => 'external-user-id',
                'permissions' => self::REALISTIC_PERMISSIONS,
            ])]),
        );
        $httpClient->queueResult('updateUserProfileAttribute', new UserProfileDto());

        $this->createService(httpClient: $httpClient)->ensureUserIdentifierAttribute(
            realm: 'master',
            dto: new EnsureUserIdentifierAttributeDto(
                attributeName: 'external-user-id',
                displayName: 'External user id',
                validators: $validators,
                requirement: $requirement,
            ),
        );
    }

    /**
     * @return list<string>
     */
    private static function methods(TestKeycloakHttpClient $httpClient): array
    {
        return array_map(static fn (array $call): string => $call['method'], $httpClient->getCalls());
    }

    public function testUndeclaredRequirementLeavesTheRealmRuleAlone(): void
    {
        $httpClient = new TestKeycloakHttpClient();
        $this->ensureOnExisting($httpClient, ['required' => ['roles' => ['admin', 'user']]], requirement: null);

        self::assertSame(['getUserProfile'], self::methods($httpClient), 'ADR 0002: nothing declared, nothing written');
    }

    public function testOptionalRemovesAnExistingRule(): void
    {
        $httpClient = new TestKeycloakHttpClient();
        $this->ensureOnExisting(
            $httpClient,
            ['required' => ['roles' => ['admin', 'user']]],
            AttributeRequirement::optional(),
        );

        self::assertSame(['getUserProfile', 'updateUserProfileAttribute'], self::methods($httpClient));
        /** @var UpdateUserProfileAttributeDto $update */
        $update = $httpClient->getCalls()[1]['args'][0];
        self::assertNull($update->getAttribute()->getRequired());
        self::assertEquals(
            AttributeRequirement::optional(),
            $update->getRequirement(),
            'the update must say "optional" explicitly: a null rule alone means "keep" in the merge',
        );
    }

    /**
     * @return iterable<string, array{array<string, mixed>, list<string>}>
     */
    public static function existingRuleAndDeclaredAdmin(): iterable
    {
        yield 'no rule yet' => [[], ['admin']];
        yield 'different rule' => [['required' => ['roles' => ['admin', 'user']]], ['admin']];
    }

    /**
     * @param array<string, mixed> $existing
     * @param list<string> $roles
     */
    #[DataProvider('existingRuleAndDeclaredAdmin')]
    public function testRequiredSetsOrChangesTheRule(array $existing, array $roles): void
    {
        $httpClient = new TestKeycloakHttpClient();
        $requirement = AttributeRequirement::required(new AttributeRequiredDto(roles: $roles));
        $this->ensureOnExisting($httpClient, $existing, $requirement);

        self::assertSame(['getUserProfile', 'updateUserProfileAttribute'], self::methods($httpClient));
        /** @var UpdateUserProfileAttributeDto $update */
        $update = $httpClient->getCalls()[1]['args'][0];
        self::assertSame($roles, $update->getAttribute()->getRequired()?->getRoles());
        self::assertSame($requirement, $update->getRequirement());
    }

    public function testValidatorsAndRequirementChangedTogetherAreWrittenOnce(): void
    {
        $httpClient = new TestKeycloakHttpClient();
        $this->ensureOnExisting(
            $httpClient,
            ['required' => ['roles' => ['admin', 'user']]],
            AttributeRequirement::optional(),
            new AttributeValidatorsDto([new LengthValidatorDto(min: 1, max: 64)]),
        );

        self::assertSame(['getUserProfile', 'updateUserProfileAttribute'], self::methods($httpClient), 'FF-2');
        /** @var UpdateUserProfileAttributeDto $update */
        $update = $httpClient->getCalls()[1]['args'][0];
        self::assertNull($update->getAttribute()->getRequired());
        self::assertArrayHasKey('length', $update->getAttribute()->getValidations());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, AttributeRequirement}>
     */
    public static function requirementAlreadyInPlace(): iterable
    {
        yield 'optional, no rule' => [[], AttributeRequirement::optional()];
        yield 'same rule' => [
            ['required' => ['roles' => ['admin']]],
            AttributeRequirement::required(new AttributeRequiredDto(roles: ['admin'])),
        ];
        yield 'same rule, realm added unknown fields' => [
            ['required' => ['roles' => ['admin'], 'customRequiredProperty' => true]],
            AttributeRequirement::required(new AttributeRequiredDto(roles: ['admin'])),
        ];
        yield 'always' => [['required' => []], AttributeRequirement::required(new AttributeRequiredDto())];
    }

    /**
     * @param array<string, mixed> $existing
     */
    #[DataProvider('requirementAlreadyInPlace')]
    public function testNothingIsWrittenWhenTheRequirementIsAlreadyInPlace(
        array $existing,
        AttributeRequirement $requirement,
    ): void {
        $httpClient = new TestKeycloakHttpClient();
        $this->ensureOnExisting($httpClient, $existing, $requirement);

        self::assertSame(['getUserProfile'], self::methods($httpClient), 'FF-2: equal means zero writes');
    }
}
