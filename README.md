# Keycloak PHP Client

Framework-agnostic Keycloak client with a service layer and a thin orchestration facade.

## Requirements

- PHP 8.4+ (tested on 8.4, 8.5 and 8.6)

## Installation

```bash
composer require apacheborys/keycloak-php-client
```

## Architecture

```mermaid
flowchart TB
    App["Application"]
    Config["KeycloakClientConfig"]
    HttpFactory["KeycloakHttpClientFactory"]
    ServiceFactory["KeycloakServiceFactory"]
    HttpFacade["KeycloakHttpClientInterface"]
    ServiceFacade["KeycloakServiceInterface"]
    Mapper["LocalKeycloakUserBridgeMapperInterface[]"]
    Resolver["LocalUserMapperResolver"]
    Keycloak["Keycloak Admin REST / OIDC"]

    App --> HttpFactory
    App --> ServiceFactory
    App --> ServiceFacade

    Config --> HttpFactory
    HttpFactory --> HttpFacade

    Mapper --> ServiceFactory
    ServiceFactory --> Resolver
    ServiceFactory --> ServiceFacade
    ServiceFacade --> HttpFacade
    ServiceFacade --> Resolver
    HttpFacade --> Keycloak
```

- `KeycloakClientConfig` - immutable connection/config value object for Keycloak client credentials.
- `KeycloakHttpClientFactory` - builds `KeycloakHttpClientInterface` from PSR-18/PSR-17 dependencies.
- `KeycloakHttpClient` - low-level HTTP facade over Keycloak Admin/OIDC endpoints.
- `KeycloakServiceFactory` - builds service graph with sane defaults around `KeycloakService`.
- `KeycloakService` - orchestration layer (user lifecycle + role sync + OIDC/JWT services composition).

Main service components:

- `KeycloakUserManagementService`
- `KeycloakRoleManagementService`
- `KeycloakUserIdentifierAttributeService`
- `KeycloakOidcAuthenticationService`
- `KeycloakJwtVerificationService`
- `KeycloakRealmService`

For incoming API tokens, use `KeycloakJwtAcceptanceServiceInterface`, implemented
by `KeycloakService`, to enforce issuer/audience restrictions as well as technical
verification. `KeycloakJwtVerificationServiceInterface` belongs only to the
lower-level `KeycloakJwtVerificationService` (signature, time and discovery/key
binding); its result alone does not determine acceptance by an application.

Recommended composition flow:

1. Build transport dependencies via `KeycloakHttpClientFactory`.
2. Build service facade via `KeycloakServiceFactory`.
3. Use `KeycloakServiceInterface` in your application code.

Core design ideas:

- the service layer is the primary integration boundary for application code;
- the transport layer maps directly to Keycloak Admin REST and OIDC endpoints underneath the service layer;
- the service layer owns multi-step workflows and application-facing orchestration;
- realm user-profile mutations are handled as lossless document updates, so unknown Keycloak fields are preserved;
- protocol mapper upsert relies on dedicated mapper endpoints instead of optional embedded fields inside client-scope list responses.

Applied patterns:

- Factory: `KeycloakHttpClientFactory`, `KeycloakServiceFactory`
- Facade: `KeycloakHttpClientInterface`, `KeycloakServiceInterface`
- Strategy + Resolver: `LocalKeycloakUserBridgeMapperInterface`, `LocalUserMapperResolver`
- Query Object: `SearchUsersDto`
- Lossless document model: `UserProfileDto`, `AttributeDto`, `UserProfileGroupDto`

## Error Handling

The HTTP layer maps Keycloak failures to typed exceptions:

- `401` -> `KeycloakAuthenticationException`
- `403` -> `KeycloakAuthorizationException`
- `404` -> `KeycloakNotFoundException`
- `409` -> `KeycloakConflictException`
- `429` -> `KeycloakRateLimitException`
- `5xx` -> `KeycloakServerException`
- token endpoint `400 invalid_grant` / `400 invalid_client` / `400 unauthorized_client` -> `KeycloakAuthenticationException`
- invalid or malformed response payload -> `KeycloakInvalidResponseException`
- transport/client failure -> `KeycloakTransportException`

Each exception carries `KeycloakErrorContext` with method, sanitized URI, status, response body, parsed `error` / `error_description`, and correlation id when available. Exception messages are safe for logs: they do not include `Authorization`, bearer tokens, `client_secret`, `refresh_token`, `access_token`, `password`, or raw sensitive query-param values, and request bodies are not stored in diagnostics by default. For token-endpoint failures, diagnostic response bodies are sanitized as well.

## Quick Start

```php
use Apacheborys\KeycloakPhpClient\DTO\Request\User\SearchUsersDto;
use Apacheborys\KeycloakPhpClient\Http\KeycloakHttpClientFactory;
use Apacheborys\KeycloakPhpClient\Service\KeycloakServiceFactory;
use Apacheborys\KeycloakPhpClient\ValueObject\KeycloakClientConfig;

// See docs/keycloak-api-client-setup.md for creating the client and its permissions.
$config = new KeycloakClientConfig(
    baseUrl: 'http://localhost:8080',
    clientRealm: 'master',
    clientId: 'backend',
    clientSecret: 'secret',
);

$httpFactory = new KeycloakHttpClientFactory();
$httpClient = $httpFactory->create(
    config: $config,
    httpClient: $psr18Client,
    requestFactory: $psr17RequestFactory,
    streamFactory: $psr17StreamFactory,
    cache: $psr6Pool, // shared and private to the app; see docs/signing-key-cache.md
    logger: $logger,  // optional: signing-key refresh failures are logged as warnings
);

$serviceFactory = new KeycloakServiceFactory();
$service = $serviceFactory->create(
    httpClient: $httpClient,
    mappers: [$yourLocalUserMapper],
);

$tokenResponse = $service->loginUser($localUser, 'PlainPassword123!');
$isValid = $service->verifyJwt(
    jwt: $tokenResponse->getAccessToken()->getRawToken(),
    allowedIssuers: ['http://localhost:8080/realms/master'],
    allowedAudiences: ['my-api'], // Configure Keycloak to include this resource in aud.
);
$freshKeycloakUser = $service->findUser($localUser);
$matchedUsers = $service->searchUsers(
    new SearchUsersDto(
        realm: 'master',
        email: 'user@example.com',
        exact: true,
    ),
);
```

## Local User Contract

When your application passes a local user object into the service layer, `KeycloakUserInterface::getId()` must return the stable local application identifier as `int`, `string` or `Ramsey\Uuid\UuidInterface`.

`KeycloakUserInterface::getKeycloakId()` may return `null`. This lets applications use this library even when their local user table cannot store the Keycloak user id. For local entities that do store it, returning the id is still recommended because it enables direct lookup and additional mapper validation.

For existing-user operations, the service layer resolves the target Keycloak user id in this order:

1. use `KeycloakUserInterface::getKeycloakId()` directly when the value is available;
2. otherwise search Keycloak users by the mapper-provided local-id attribute DTO;
3. throw `LogicException` when the local-id lookup does not return exactly one Keycloak user.

The local-id lookup attribute is provided by `LocalKeycloakUserBridgeMapperInterface::getLocalUserIdAttribute(...)` as `AttributeValueDto`. That DTO carries both the attribute name and the lookup value, so `KeycloakUserLookup` does not read `KeycloakUserInterface::getId()` directly. The same DTO can also be used in `CreateUserProfileDto` and `UpdateUserProfileDto` attribute collections. Use `LocalKeycloakUserBridgeMapperInterface::DEFAULT_LOCAL_USER_ID_ATTRIBUTE_NAME` (`external-user-id`) when the default convention is enough.

Mapper-created DTOs still carry identity metadata:

- `UpdateUserDto::getUserId()` and `DeleteUserDto::getUserId()` may contain the target Keycloak user id, but the service layer is authoritative and will populate it before calling HTTP;
- `UpdateUserDto::getLocalUserId()` and `DeleteUserDto::getLocalUserId()` contain the local id from `KeycloakUserInterface::getId()`;
- the local id is metadata for service validation and is not sent in the Keycloak JSON payload.

For creation there is no Keycloak user id yet. If you need to persist the local id in Keycloak, map it into `CreateUserProfileDto` attributes, for example through an `external-user-id` attribute.

`updateUser(...)` matches old and new local versions by `getId()`. If either version exposes a Keycloak id, the service validates that the mapper-created DTO targets the same Keycloak user. `deleteUser(...)` performs the same local-id validation against the mapper-created delete DTO.

`findUser(...)` resolves the realm through your mapper, resolves the target Keycloak id with the same Keycloak-id-first/local-id-attribute strategy, and then loads the current representation through the dedicated user-by-id endpoint.

For user repository search, the service layer also exposes `searchUsers(SearchUsersDto $dto)`. `SearchUsersDto` is accepted directly because it acts as a stable query object with realm, filters and pagination, not as a raw HTTP request payload.

Role synchronization is controlled by `LocalKeycloakUserBridgeMapperInterface::prepareLocalUserRolesForKeycloakUserCreation(...)` and `prepareLocalUserRolesForKeycloakUserUpdate(...)`. Those methods return `UserRolesDto` with final Keycloak role names, including any application-specific prefixes or suffixes. Returning null or an empty role list means the service skips role synchronization for that operation; returning roles means the service creates missing realm roles and synchronizes user mappings.

User profile mapping and role mapping are separate contracts. User management does not request available roles or read roles from `CreateUserProfileDto` / `UpdateUserDto`; role synchronization resolves the target user through the shared service-layer lookup helper and then applies only the role diff.

For the full mapper contract, attribute DTO guidance and identity-resolution rules, see [docs/local-user-mapping.md](docs/local-user-mapping.md).

## Recommended Integration Style

Application code should integrate with `KeycloakServiceInterface`.

Why:

- it keeps Keycloak-specific orchestration out of application code;
- it centralizes mapper resolution, branching decisions and workflow defaults;
- it lets the transport layer stay replaceable and specialized without becoming your runtime API.

`KeycloakHttpClientInterface` still exists, but it should be treated as infrastructure used by the service layer and by custom library extensions, not as the normal application entry point.

## User Identifier Attribute Quick Example

```php
use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\EnsureUserIdentifierAttributeDto;

$service->ensureUserIdentifierAttribute(
    realm: 'master',
    dto: new EnsureUserIdentifierAttributeDto(
        attributeName: 'external-user-id',
        displayName: 'External user id',
        createIfMissing: true,
        exposeInJwt: true,
        clientScopeName: 'profile',
        jwtClaimName: 'external_user_id',
    ),
);
```

Behavior:

- if the user-profile attribute is missing and `createIfMissing=false` -> throws exception;
- if missing and `createIfMissing=true` -> creates attribute in realm user profile;
- if `exposeInJwt=true` -> resolves the target client scope and creates or updates protocol mapper in selected client scope;
- if `validators` is given -> declares those validators on the attribute, keeping validators configured in Keycloak for other types;
- only administrators may edit the attribute (it decides which local user a token belongs to): it is created that way, and `user` is removed from the edit permission of an existing attribute.

An auto-created identifier attribute is optional unless you declare otherwise with `requirement`:
`AttributeRequirement::required(new AttributeRequiredDto(roles: ['admin', 'user']))`. Keycloak blocks the login
of a user who lacks a required attribute ("Account is not fully set up"), so make it required only once every
existing user has a value.

Attribute validators (the realm settings **User profile** tab) are modelled as typed DTOs, one per Keycloak validator type:

```php
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\AttributeValidatorsDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\LengthValidatorDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\PatternValidatorDto;

$validators = new AttributeValidatorsDto([
    new LengthValidatorDto(min: 3, max: 36),
    new PatternValidatorDto(pattern: '^[a-z0-9-]+$', errorMessage: 'invalid-external-id'),
]);
```

See [User Profile Attributes](docs/user-profile-attributes.md#attribute-validators) for the supported validators and the read/write semantics.

This workflow is intended for bootstrap or migration-like initialization of application-specific identifier attributes:

- the application can ensure that a realm contains the attribute it depends on;
- the same identifier can be exposed as a JWT claim to avoid extra lookups to Keycloak or another repository on hot paths;
- the implementation keeps the supported surface intentionally small while preserving unknown upstream Keycloak fields.

## Documentation

Detailed docs are in [`docs/README.md`](docs/README.md):

- creating the Keycloak API client and its permissions ([tutorial](docs/keycloak-api-client-setup.md));
- architecture and layering;
- local user and mapper contract;
- service-layer orchestration and responsibilities;
- transport-layer modules and contracts;
- the signing-key cache for JWT verification and choosing a cache pool ([guide](docs/signing-key-cache.md));
- DTO namespace layout and placement rules;
- user profile attributes and JWT exposure flow;
- client scopes and protocol mappers;
- testing strategy and local checks;
- optional E2E tests against a real Keycloak ([guide](docs/e2e-testing.md)).

Changes and upgrade notes are in [`CHANGELOG.md`](CHANGELOG.md). Design decisions (ADRs) for this
library and its Symfony bundle are kept in
[keycloak-cluster/docs/architecture](https://github.com/apacheborys/keycloak-cluster/blob/main/docs/architecture/README.md).

## Quality Checks

```bash
composer test
composer phpcs
composer phpstan
composer rector
```

Optional, against a real Keycloak (skipped unless configured, see [docs/e2e-testing.md](docs/e2e-testing.md)):

```bash
composer test:e2e
```

## License

MIT. See [LICENSE](LICENSE).
