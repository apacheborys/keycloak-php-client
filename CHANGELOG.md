# Changelog

All notable changes to this project are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/); the project follows
[Semantic Versioning](https://semver.org/). On `0.x` a minor release may change behavior or
public API, so `^0.1` does not pull it: upgrading is an explicit step, described below.

Design decisions behind these changes are recorded in
[keycloak-cluster/docs/architecture](https://github.com/apacheborys/keycloak-cluster/blob/main/docs/architecture/README.md)
(ADR 0003–0008).

## [Unreleased]

## [0.11.0] — 2026-12-31

No upgrade steps for applications. A class that implements `UserManagementHttpClientInterface` itself must return
`?UuidInterface` from `createUser()`; one that implements `KeycloakUserManagementServiceInterface` must add
`findUsersByLocalId()`.

### Added

- `findUsersByLocalId()` on the user management service: the users holding the local id attribute, up to two
  (keycloak-cluster ADR 0019: one is a link, two a conflict).
- `KeycloakErrorContext::getRetryAfterSeconds()`: the wait a 429 or 503 asked for, in seconds (keycloak-cluster
  TDD-010 §4.1, TASK-093). A date in `Retry-After` gives null.

### Changed

- `UserManagementHttpClientInterface::createUser()` returns the new user's id, from the `Location` header.
- `createUser()` and `createUserWithoutPassword()` read the new user by that id. They searched by email, which
  failed when another user had the same email (a realm with `duplicateEmailsAllowed`). The email search stays for a
  server that sends no `Location`.

## [0.10.0] — 2026-12-31

No upgrade steps for applications. A class that implements `KeycloakUserManagementServiceInterface` or
`UserManagementHttpClientInterface` itself must add the new methods.

### Added

For bulk migration and the time both systems accept logins (keycloak-cluster ADR 0019, ADR 0020, TDD-010,
TASK-091):

- `KeycloakUserManagementServiceInterface::createUserWithoutPassword()` (and on `KeycloakService`, with the role
  sync of `createUser`) creates a user with no credential and required actions (`KeycloakRequiredAction`), `UPDATE_PASSWORD` by default. It is
  for a user whose hash cannot be exported: the user sets a password at the first login, never a random secret.
- `CreateUserDto` takes `requiredActions`, a list of `KeycloakRequiredAction`.
- `setPassword(SetUserPasswordDto)` on the HTTP client sets a password by Keycloak id, without reading the user
  first: the forward of a password changed in the app. The password is a `#[SensitiveParameter]`.
- `getUserCredentials(GetUserCredentialsDto)` lists a user's credentials as `KeycloakUserCredential`: type, and for
  a password the algorithm of its hash (`argon2`, or a legacy-hash id such as `php-bcrypt`), never the secret.
- The e2e tests check, against Keycloak, that:
  - a user created without a password must set one;
  - `setPassword` lets the user log in;
  - an imported hash shows its legacy id until the first login, and Keycloak's own algorithm after it.

### Changed

- `resetPassword()` and `setPassword()` share one request builder; the request is unchanged.

## [0.9.0] — 2026-12-29

No upgrade steps: this release only adds API.

### Added

- PSR-16 caches (keycloak-cluster TDD-006 §4.2, TASK-076). `KeycloakHttpClientFactory::create()`,
  `createClientCredentialsTokenProvider()` and `createEventStoreHttpClient()` take
  `CacheItemPoolInterface|CacheInterface|null`. A PSR-16 cache is wrapped in the new `Cache\SimpleCachePool`, a
  PSR-6 pool over PSR-16; an object that is both is used as PSR-6. Apps whose cache is PSR-16 (Laravel, Yii3) need
  no `symfony/cache` adapter. A failing store reads as a miss and is logged, as symfony/cache's adapters do.
  Keys that PSR-16 does not guarantee are hashed; see
  [docs/signing-key-cache.md](docs/signing-key-cache.md#choosing-the-cache-pool).
- Requires `psr/simple-cache ^3.0`.

## [0.8.0] — 2026-12-27

No upgrade steps: this release only adds API.

### Added

- Keycloak events (keycloak-cluster TASK-061, ADR 0015; see [docs/keycloak-events.md](docs/keycloak-events.md)):
  - `Webhook\WebhookSignatureVerifier` checks `X-Keycloak-Signature` from keycloak-event-delivery: HMAC-SHA256
    over the timestamp and the raw body, a 300 s replay window, several secrets for rotation, and a reason code
    on refusal (`WebhookSignatureException::getReason()`). Checked against the extension's shared vectors.
  - `Event\EnvelopeParser` reads envelope v1 into one read-only class per type (`UserCreated`, `UserUpdated`, …).
    An unknown type gives `UnknownKeycloakEvent`; only an unknown `specversion` or a broken envelope throws.
  - `Event\KeycloakEventFeed` reads Keycloak's stored user and admin events from a cursor, oldest first, with a
    60 s overlap and no repeats, as the same typed events. It needs Keycloak 26.8 (event ids, millisecond
    `dateFrom`, `direction=asc`) and throws `EventFeedUnsupportedException` on older versions.
    `KeycloakHttpClientFactory::createEventStoreHttpClient()` gives the client it reads through (role
    `view-events`, plus the `kc-admin-api` scope on 26.8).
  - `Event\StoredEventMapper` maps stored events with the extension's table, checked against its shared mapping
    vectors. Only ids, type names and changed field names leave it: no IP addresses, usernames or values.

## [0.7.0] — 2026-12-26

Upgrade note: only access tokens pass `verifyJwt()` with allowlists now. If you passed ID tokens to it, send the
access token instead. The low-level `KeycloakJwtVerificationServiceInterface` still checks signature and time only.

### Security

- `KeycloakServiceInterface::verifyJwt()` (the acceptance path, used by the Symfony bundle) accepts only access
  tokens, `typ` "Bearer". Keycloak signs ID tokens with the same key and issuer, and their audience is the client:
  an application whose allowed audiences include its own client id could have accepted an ID token. Until now only
  the missing `scope` claim kept ID tokens out. Other types (`ID`, `Refresh`, `Logout`) are rejected with the
  reason `token_type_not_allowed`, and so are DPoP-bound tokens, whose proof the library does not check. The
  low-level `KeycloakJwtVerificationServiceInterface` is unchanged. Audit finding A1, keycloak-cluster TASK-053.

## [0.6.0] — 2026-12-26

Upgrade notes (two changes may need action):

- If your application uses `php-http/discovery` (for example `Psr18ClientDiscovery`) and got it only through this
  library, add it to your own `composer.json`: `composer require php-http/discovery`.
- Tokens without role claims now verify, with no roles. If you relied on `verifyJwt()` rejecting them, check roles
  explicitly.
- Code that used classes from `Http\Internal` or `Service\Internal` should move to the public interfaces and
  factories: those classes are now `@internal`.

### Fixed

- A token without `realm_access`, `resource_access` or the `account` client parses, with no roles there.
  Keycloak leaves those claims out when a realm drops its default roles, and `verifyJwt()` used to return false for
  every such token. The role getters keep their types: `getRealmAccess()` returns `['roles' => []]`, and
  `getResourceAccess()` returns `[]`.

### Changed

- Classes in the `Http\Internal` and `Service\Internal` namespaces are marked `@internal`, and
  `docs/architecture.md` says so: they are not public API. The unused `KeycloakHttpCore::decodeJson()` is removed.

- `php-http/discovery` is no longer required: nothing in the library used it. An application that relied on it
  arriving with this library requires it itself.
- `ext-openssl` (JWT signatures) and `ext-ctype` (hash checks) are declared requirements; they were used but not
  declared.
- The `composer.json` no longer points Symfony Flex at a bundle class that does not exist, and no longer suggests
  packages for it.

### Changed (development only)

- Sweep: the `NormalizesValidatorConfig` trait is marked `@internal`; `docs/testing-and-quality.md` lists today's
  commands.
- The PHPStan test baseline is cleared and `phpstan-baseline.neon` removed: `src`, `tests` and `scripts` pass level max
  with no baseline. The 7 remaining inline ignores each give a reason (tests that pass wrong types on purpose, and
  the deprecated `HashAlgorithm::BCRYPT` alias that must keep working).
- `composer deps:check`: `composer validate --strict`, `composer normalize --dry-run` (ergebnis/composer-normalize),
  `composer audit` and shipmonk/composer-dependency-analyser (unused and shadow dependencies). Part of
  `composer check` and of CI.

## [0.5.2] — 2026-12-25

### Fixed

- A token with `acr` "0" is accepted. Keycloak issues it for a session re-used through the SSO cookie, and
  `JwtPayload` rejected it as empty, so `verifyJwt()` returned false for such users. Found by mutation testing.

### Changed

- A rejected payload names its claim: `Assert\InvalidArgumentException::getPropertyPath()` is the claim
  (`exp`, `resource_access.backend.roles`, …), and a missing claim says `The required claim "exp" is missing.`
- `JsonWebToken::fromRawToken()` says what is wrong with a malformed token (part count, base64url, JSON object).
- `KeycloakJwtVerificationService` takes an optional PSR-20 clock for its time checks; without one it uses the
  system time, as before.

### Changed (development only)

- Mutation testing with Infection for the security-critical code: JWT verification and its claims, the signing-key
  cache, password DTOs and credential export, user writes (`composer test:mutation`). The floor is 95 % MSI
  (covered code: 96 % at introduction) and only goes up.
- Line-coverage floor of 85 % (`composer test:coverage`, pcov; `scripts/check-coverage.php`). It only goes up.
- Code style: PHP CS Fixer with PER-CS 2.0, on `src` and `tests` (`composer cs:fix` applies it). PHP_CodeSniffer
  keeps the 120-character limit, PSR-1 and the ban on debug functions. `composer cs:check` replaces
  `composer phpcs`.

## [0.5.1] — 2026-12-25

### Fixed

- `JwtPayload` checks every claim it maps before using it. A non-string role, a client entry without `roles`, or a
  non-string `sub`, `client_id`, `clientHost` or `clientAddress` now fails with the usual
  `Assert\InvalidArgumentException` instead of a `TypeError`.
- `JwtPayload::getResourceAccess()` is documented as `array<string, array{roles: list<string>}>`. The old PHPDoc
  named a `backend` client that no token carries.
- An endpoint that must return a JSON object but returns a list now fails with
  `KeycloakInvalidResponseException`.

### Changed (development only)

- PHPStan runs at `max` on `src` and `tests`, with the strict, deprecation, PHPUnit and beberlei/assert rules. The
  errors that remain in tests are listed in `phpstan-baseline.neon`, and that list may only shrink.
- `phpunit/phpunit ^13.5`, because `expectExceptionMessage()` is deprecated.

## [0.5.0] — 2026-12-25

Imports PHP and Symfony password hashes through
[keycloak-legacy-hash](https://github.com/apacheborys/keycloak-legacy-password-hash-provider-extension) 0.1
(keycloak-cluster ADR 0011, TDD-003 §4.6). Guide: [Importing password hashes](docs/importing-password-hashes.md).

### Added

- `HashAlgorithm` cases for the provider's ids: `PHP_ARGON2`, `PHP_BCRYPT`, `SYMFONY_MESSAGE_DIGEST`,
  `SYMFONY_PBKDF2`.
- `PasswordDto` named constructors that choose the id and reject a malformed hash at once:
  - `fromPhpHash($hash, $symfonyPrehash)`;
  - `symfonyMessageDigest(...)`;
  - `symfonyPbkdf2(...)`;
  - `md5($hash)`.
- `PasswordDto::$hashParameters`, sent as Keycloak's `credentialData.additionalParameters`.

### Fixed

- **The salt is sent base64-encoded**, because Keycloak decodes `secretData.salt` as base64. On 0.4, a user imported
  with a salt could not log in.
  - Upgrading: pass the salt as stored. If you base64-encoded it yourself to work around this, stop.
  - An empty salt is no longer sent.

### Changed

- `PasswordDto` no longer requires `hashIterations` and `hashSalt` for a hash; `hashIterations` is informational.
  Building a credential no longer throws when they are missing.

### Deprecated

- `HashAlgorithm::BCRYPT` and `HashAlgorithm::ARGON`. They still work: the provider keeps `bcrypt` and `argon` as
  aliases. Upgrading: replace
  `new PasswordDto(hashedPassword: $h, hashAlgorithm: HashAlgorithm::BCRYPT, hashIterations: ..., hashSalt: '')`
  (and the `ARGON` form) with `PasswordDto::fromPhpHash($h)`.
- The old `extension-password-hashprovider` 0.0.1 jar knows only `bcrypt`, `argon` and `md5`. Install
  keycloak-legacy-hash 0.1 before you use the new ids.

## [0.4.0] — 2026-12-25

Works with Keycloak 26.8 (checked on 26.8.4) and still with 26.0 (26.0.5).

### Changed

- **`JwtPayload::getJti()` returns `string`** (it returned `UuidInterface`). Keycloak 26.8 prefixes the token id with
  the grant type, e.g. `trrtcc:<uuid>`, and RFC 7519 makes `jti` an opaque string; on 0.3 every token from such a
  Keycloak failed to parse ("invalid response" for the token endpoint). Upgrading: if you called
  `getJti()->toString()`, call `getJti()`.

### Fixed

- The user `access` object: Keycloak 26.8 sends only the granted flags (`{"manage": true}`). A missing flag now means
  not granted; on 0.3 user lookups failed with "invalid response".

### Documentation

- Keycloak 26.8+ accepts only Admin API tokens with the Admin API audience: add the built-in client scope
  `kc-admin-api` to the API client as a default scope ([API client setup](docs/keycloak-api-client-setup.md)). The
  E2E suite does it when it provisions its client.

## [0.3.1] — 2026-12-25

### Fixed

- **A failed `refreshSigningKeys()` no longer blocks request paths for the refresh interval** (ADR 0008
  Addendum 2). In 0.3.0 a warm-up or cron run that could not reach Keycloak held the 30-second interval, so
  with an empty cache every token verification failed until it passed. Now the first request fetches the keys;
  processes already waiting still stop at once. No API change.

## [0.3.0] — 2026-12-24

Signing keys and discovery are cached by new rules ([Signing-Key Cache](docs/signing-key-cache.md), ADR 0008).

### Changed

- **The realm's signing keys are cached as one set**, trusted for 10 minutes (it was one entry per `kid`
  for 24 hours). A token with an unknown `kid` refreshes the set at most once per 30 seconds per realm,
  so arbitrary `kid` values no longer turn into requests to Keycloak.
- **Keycloak outages are tolerated for a bounded time:** when a refresh fails, the last good set is used
  for up to 1 hour after it expires, with one warning per retry interval. Then verification fails closed.
- **Discovery is cached for 1 hour** (it was 24 hours), with the same retry limit and grace period during
  outages, and is refetched early when its `jwks_uri` answers 404.
- **Without a cache pool, keys are still cached** in memory for the lifetime of the client object. Before,
  nothing was cached.
- **Key selection is strict:** the key must be RSA, have `use` `sig` (or none) and the token's `alg` (or
  none). Encryption keys in the realm's set are never used. Keys are built from `n`/`e`, so keys
  without `x5c` verify.
- A JWKS that contains other key types (EC, symmetric) or an incomplete key no longer fails as a whole:
  those entries are skipped.
- **No avalanche of refreshes from many processes:** near the end of each TTL, lookups refresh early with a
  rising probability, so processes sharing a pool do not all refresh at expiry. After a deploy or a cache clear,
  processes that lose the refresh wait for the winner's result (up to 1 second each for discovery and keys)
  instead of rejecting valid tokens.
- A token with an unsupported `alg` is rejected before any request.
- **BC break:** `KeycloakHttpClientInterface::getJwk()` is removed. Use `findSigningKey(realm, kid, alg)`.
- **BC break:** `KeycloakHttpClientInterface::getJwks(realm, jwksUri)` is now `getJwks(realm)`. It returns
  the set the cache trusts and throws `SigningKeysUnavailableException` when there is none.
- **BC break:** `OidcInteractionHttpClientInterface::getJwk()` and `JwksDto::findByKid()` are removed
  (use `JwksDto::findSigningKey(kid, alg)`). `JwkDto::getUse()` / `getAlg()` may return null.
- **BC break:** the `KeycloakHttpClient` constructor takes `?SigningKeyCachePolicy`, `?ClockInterface` and
  `?LoggerInterface` in place of `$openIdConfigurationTtl` / `$jwkByKidTtl`; the constants
  `OPENID_CONFIGURATION_TTL` and `JWK_BY_KID_TTL` are removed. Most code builds it through the factory
  and is not affected.

### Added

- `ValueObject\SigningKeyCachePolicy` (TTL, refresh interval, stale grace, discovery TTL, refresh-ahead
  ratio, cold-start wait) and the
  optional `signingKeyCachePolicy` argument of `KeycloakClientConfig`.
- Optional `logger` and `clock` (PSR-20) arguments of `KeycloakHttpClientFactory::create()`.
  New dependency: `psr/clock ^1.0`.
- `Exception\SigningKeysUnavailableException`.
- `KeycloakHttpClientInterface::refreshSigningKeys(realm)` for a scheduled command (cron). See
  [Scheduled refresh](docs/signing-key-cache.md#scheduled-refresh-cron).

### Upgrading from 0.2

1. Require `apacheborys/keycloak-php-client: ^0.3`.
2. If you call `getJwk()` directly, use `findSigningKey($realm, $kid, $alg)`. If you call `getJwks()`, drop the
   `jwksUri` argument.
3. Pass a PSR-6 pool shared by your application's processes, and keep it private to the application:
   cached keys are trusted. See [Choosing the cache pool](docs/signing-key-cache.md#choosing-the-cache-pool).
4. Optionally pass a logger to see refresh failures, and a `SigningKeyCachePolicy` to change the defaults.
5. Optionally schedule `refreshSigningKeys()` every 5 minutes with the same pool as your web processes.

## [0.2.0] — 2026-12-24

### Changed

- **The identifier attribute is optional unless you declare otherwise.** `ensureUserIdentifierAttribute()`
  used to create it with `required: {roles: [admin, user]}`. It now creates it without a
  `required` rule. Declare the rule you want with the new `requirement` argument of
  `EnsureUserIdentifierAttributeDto`. When you declare one, an existing attribute is reconciled to it
  in the same single write as validators and permissions. If you leave it out, the rule stored in
  the realm stays as it is.
- The identifier attribute is created with `permissions.edit: [admin]`. On every ensure the client
  takes `user` out of `edit` and makes sure `admin` is there. Other entries are kept. This is the
  fix also shipped in 0.1.1 (security advisory GHSA-9w52-vfcx-64q8).
  This applies to every attribute ensured through `ensureUserIdentifierAttribute()`, not only the
  identifier: the Symfony bundle uses it for each synced `attributes_map` entry, so those become
  admin-editable too and users can no longer change them in the Account Console.
- **BC break:** user-profile DTOs moved from `DTO\Response\Realm\UserProfile\*` to
  `DTO\Realm\UserProfile\*`. They are used for both requests and responses now.
  - `AttributeDto`, `AttributeRequiredDto`, `UserProfileDto`, `UserProfileGroupDto`;
  - `Validators\AttributeValidatorDto`, `AttributeValidatorInterface`, `AttributeValidatorType`,
    `AttributeValidatorsDto`.
- **BC break:** `RealmSettingsManagementHttpClientInterface` was renamed to
  `UserProfileManagementHttpClientInterface`. `KeycloakHttpClientInterface` extends it and also
  gained user-profile group methods.
- **BC break:** `AttributeDto`:
  - the constructor gained `group` and `selector` before `extra`. Pass `extra` by name.
  - `getAnnotations()` returns `AttributeAnnotationsDto` instead of an array.
- **BC break:** `AttributeValidatorsDto` rejects two validators of the same type.
- An update removes what the caller took out of the attribute. Fields the client does not model
  are still preserved.

### Added

- `ValueObject\AttributeRequirement`: `optional()` and `required(AttributeRequiredDto)`.
- `AttributeDto::withRequired()` and `withPermissions()`.
- On `AttributeDto`: typed annotations, group and selector, with `with*`/`without*` helpers.
- `UpdateUserProfileAttributeDto` accepts an `AttributeRequirement`. An explicit `optional()`
  removes a stored rule, which a plain merge keeps.
- Typed validator DTOs for all built-in Keycloak validators, plus `AttributeValidatorFactory`.
- User-profile group management: create, update and delete.
- Tested on PHP 8.4, 8.5 and 8.6.

### Upgrading from 0.1

1. **Update the namespaces** of the user-profile DTOs and of the renamed interface (see Changed).
2. **Decide on the requirement.**
   - If you want the attribute required, declare it, for example
     `requirement: AttributeRequirement::required(new AttributeRequiredDto(roles: ['admin']))`.
   - If you do nothing, an existing realm keeps the rule 0.1 wrote.
3. **Repair a realm that 0.1 made required.** Declare `requirement: AttributeRequirement::optional()`
   and run ensure (or the bundle's bootstrap) once. The 0.1 rule `required: {roles: [admin, user]}`
   breaks users who have no value for the attribute, such as the realm admin, service accounts and
   users created before the migration. It shows up in one of two ways:
   - **Login blocked:** a password grant fails with "Account is not fully set up", and a browser
     login is sent to the "update profile" step. This happens while users may still edit the
     attribute, that is, in realms set up by client ≤ 0.1.0 that have not run 0.1.1+ yet.
   - **User sync fails:** when only admins may edit the attribute (0.1.1+), login works. But
     creating or updating such a user through the admin API fails with
     `error-user-attribute-required`.
4. **Where the application cannot run**, remove the rule with `kcadm`. Replace `external-user-id`
   with your attribute name:

   ```sh
   kcadm.sh get users/profile -r <realm> > profile.json
   jq '(.attributes[] | select(.name == "external-user-id")) |= del(.required)' profile.json > fixed.json
   kcadm.sh update users/profile -r <realm> -f fixed.json
   ```

## [0.1.2] — 2026-12-24

### Changed

- Tested on PHP 8.4, 8.5 and 8.6.

## [0.1.1] — 2026-12-24

### Security

- The identifier attribute is created with `permissions.edit: [admin]`, and ensure removes `user`
  from `edit` of an existing attribute; this applies to every attribute ensured through the service, not
  only the identifier. Run ensure (or the bundle's bootstrap) once after upgrading.
  See [GHSA-9w52-vfcx-64q8](https://github.com/apacheborys/keycloak-php-client/security/advisories/GHSA-9w52-vfcx-64q8).

[Unreleased]: https://github.com/apacheborys/keycloak-php-client/compare/0.11.0...HEAD
[0.11.0]: https://github.com/apacheborys/keycloak-php-client/compare/0.10.0...0.11.0
[0.10.0]: https://github.com/apacheborys/keycloak-php-client/compare/0.9.0...0.10.0
[0.9.0]: https://github.com/apacheborys/keycloak-php-client/compare/0.8.0...0.9.0
[0.8.0]: https://github.com/apacheborys/keycloak-php-client/compare/0.7.0...0.8.0
[0.7.0]: https://github.com/apacheborys/keycloak-php-client/compare/0.6.0...0.7.0
[0.6.0]: https://github.com/apacheborys/keycloak-php-client/compare/0.5.2...0.6.0
[0.5.2]: https://github.com/apacheborys/keycloak-php-client/compare/0.5.1...0.5.2
[0.5.1]: https://github.com/apacheborys/keycloak-php-client/compare/0.5.0...0.5.1
[0.5.0]: https://github.com/apacheborys/keycloak-php-client/compare/0.4.0...0.5.0
[0.4.0]: https://github.com/apacheborys/keycloak-php-client/compare/0.3.1...0.4.0
[0.3.1]: https://github.com/apacheborys/keycloak-php-client/compare/0.3.0...0.3.1
[0.3.0]: https://github.com/apacheborys/keycloak-php-client/compare/0.2.0...0.3.0
[0.2.0]: https://github.com/apacheborys/keycloak-php-client/compare/0.1.2...0.2.0
[0.1.2]: https://github.com/apacheborys/keycloak-php-client/compare/0.1.1...0.1.2
[0.1.1]: https://github.com/apacheborys/keycloak-php-client/compare/0.1.0...0.1.1
