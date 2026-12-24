# User Profile Attributes

This section describes realm user-profile attributes (`/admin/realms/{realm}/users/profile`) and service-level orchestration for custom identifier attributes.

## Why This Feature Exists

Some applications need one or more stable identifiers that:

- exist as explicit Keycloak user-profile attributes;
- can be initialized automatically during bootstrap or migration-like flows;
- are exposed directly in JWT payloads to avoid additional round-trips to Keycloak or another repository at runtime.

`KeycloakUserIdentifierAttributeService` exists to turn that requirement into one application-facing operation instead of several low-level Admin REST calls.

## Service DTO

`EnsureUserIdentifierAttributeDto` (service-level):

- `attributeName`
- `displayName`
- `createIfMissing`
- `exposeInJwt`
- `clientScopeName` (default: `profile`)
- `jwtClaimName` (default: kebab-case to snake_case conversion)
- `protocolMapperName` (default: `<displayName> attribute`)
- `validators` (default: `null`, see [Attribute Validators](#attribute-validators))

## The Attribute Model

`AttributeDto` mirrors Keycloak's `UPAttribute`, so everything the Admin Console offers on
**Realm Settings -> User profile -> Attributes** has a typed counterpart:

| Console field | `AttributeDto` | Keycloak JSON |
|---|---|---|
| Name | `name` | `name` |
| Display name | `displayName` | `displayName` |
| Multivalued | `multivalued` | `multivalued` |
| Attribute group | `group` | `group` |
| Enabled when | `selector` (`AttributeSelectorDto`) | `selector.scopes` |
| Required field | `required` (`AttributeRequiredDto`) | `required` |
| Required for | `required->getRoles()` | `required.roles` |
| Required when | `required->getScopes()` | `required.scopes` |
| Who can edit / view | `permissions` | `permissions.edit` / `permissions.view` |
| Validations | `validators` ([below](#attribute-validators)) | `validations` |
| Annotations | `annotations` | `annotations` |

Fields Keycloak may add later are still preserved through `extra`, both on the attribute and inside
`required` and `selector`.

### Enabled when, Required for, Required when

`selector` ("Enabled when") and `required.scopes` ("Required when") are evaluated against the client
scopes of a **login request** - both default and optional scopes count. In the admin and account
console contexts scopes are not evaluated, which has a practical consequence:

- an attribute with only `required.scopes` is **not** required when an administrator creates a user
  through the Admin REST API;
- an attribute with `required.roles` containing `admin`, or with an empty `required`, **is**.

Keycloak rejects a scope that is not a client scope of the realm, in either field.

`AttributeSelectorDto` without scopes means the same as no selector at all: always enabled. The
library omits an empty selector from the document rather than sending `selector: {}`.

### Attribute groups

The **Attribute groups** tab is the `groups` part of the same document, modelled by
`UserProfileGroupDto` (`name`, `displayHeader`, `displayDescription`, `annotations`).

An attribute's `group` must name a group that exists in the same document - Keycloak answers
`Attribute 'x' references unknown group 'y'` otherwise. The same rule applies in reverse: a group
cannot be deleted while an attribute still references it, so move the attribute out first:

```php
$client->updateUserProfileAttribute(
    new UpdateUserProfileAttributeDto(realm: $realm, attribute: $attribute->withGroup(null)),
);
$client->deleteUserProfileGroup(new DeleteUserProfileGroupDto(realm: $realm, groupName: 'company'));
```

`UserProfileDto` exposes the group side of the document with `hasGroup()`, `getGroup()`,
`getAttributesOfGroup()`, `withAppendedGroup()`, `withUpdatedGroup()` and `withoutGroup()`.

### Annotations

Annotations drive how Keycloak renders the attribute on the login, registration and account forms.
`AttributeAnnotationsDto` models them with the same lenient-read / strict-write split as the
validators, and `AttributeAnnotation` lists the keys Keycloak documents:

| Annotation | Meaning | Typed read |
|---|---|---|
| `inputType` | form control, see `InputType` | `getInputType()` / `getInputTypeValue()` |
| `inputTypePlaceholder` | placeholder of an empty field | `getPlaceholder()` |
| `inputHelperTextBefore` / `inputHelperTextAfter` | help text above / below the field | `getHelperTextBefore()` / `getHelperTextAfter()` |
| `inputOptionLabels` | option labels, keyed by option value | `getOptionLabels()` |
| `inputOptionLabelsI18nPrefix` | i18n prefix for those labels | `getOptionLabelsI18nPrefix()` |
| `inputTypeSize` | visible size of a select | `getSize()` |
| `inputTypeCols` / `inputTypeRows` | textarea geometry | `getCols()` / `getRows()` |
| `inputTypeMaxlength` / `inputTypeMinlength` | accepted number of characters | `getMaxLength()` / `getMinLength()` |
| `inputTypeMax` / `inputTypeMin` | bounds of a number, range or date control | `getMax()` / `getMin()` |
| `inputTypeStep` | granularity of a number or range | `getStep()` |
| `inputTypePattern` | HTML5 `pattern` attribute | `getPattern()` |
| `kcNumberFormat` / `kcNumberUnFormat` | number display format and what is stripped before storing | `getNumberFormat()` / `getNumberUnFormat()` |

Declaring is strict, so a misspelled input type fails in the application instead of being ignored by
Keycloak at render time:

```php
$attribute = $attribute
    ->withAnnotation(AttributeAnnotation::INPUT_TYPE, InputType::SELECT)
    ->withAnnotation(AttributeAnnotation::INPUT_OPTION_LABELS, ['alpha' => 'Alpha', 'beta' => 'Beta'])
    ->withoutAnnotation(AttributeAnnotation::INPUT_TYPE_PLACEHOLDER);
```

Reading is lenient: `AttributeAnnotationsDto::fromKeycloakArray()` keeps whatever the realm holds,
and a value the typed rules would refuse simply reads as absent (`getInputType()` returns `null`
while `getInputTypeValue()` still shows the raw string).

Two things follow from Keycloak's own behaviour:

- **Annotation values are not all strings.** `inputOptionLabels` is an object, and numeric settings
  arrive as numbers or as strings depending on who wrote them. Values are stored exactly as given and
  converted only in the getters, so re-saving a realm never rewrites someone else's representation.
- **Keycloak accepts any annotation key.** Unknown keys are carried through and readable with
  `get()` / `getExtra()`, so a key this library does not model is never lost.

`fromKeycloakArray()` is also the way to write a value the library does not model yet - an
`inputType` from a newer Keycloak, say - without waiting for `InputType` to gain the case:

```php
$attribute->withAnnotations(
    AttributeAnnotationsDto::fromKeycloakArray(
        $attribute->getAnnotations()->toKeycloakArray() + ['inputType' => 'html5-week'],
    ),
);
```

Group annotations (`UserProfileGroupDto`) stay an untyped map: they are not form-rendering hints and
Keycloak documents no keys for them.

## Attribute Validators

Keycloak stores the validators of an attribute under `validations`, as a JSON object keyed by
validator type, which is what the **User profile** tab of realm settings edits:

```json
{
  "name": "external-user-id",
  "validations": {
    "length": {"min": 3, "max": 36},
    "pattern": {"pattern": "^[a-z0-9-]+$", "error-message": "invalid-external-id"}
  }
}
```

The library models this with one DTO per validator type, all implementing
`AttributeValidatorInterface` and living in
`DTO\Realm\UserProfile\Validators`.

### Supported Validators

Each typed DTO exposes exactly the configuration options Keycloak publishes for that validator under
`componentTypes["org.keycloak.validate.Validator"]` in `/admin/serverinfo`:

| Validator type | DTO | Configuration |
|---|---|---|
| `length` | `LengthValidatorDto` | `min`, `max`, `trim-disabled` |
| `integer` | `IntegerValidatorDto` | `min`, `max` |
| `double` | `DoubleValidatorDto` | `min`, `max` |
| `multivalued` | `MultivaluedValidatorDto` | `min`, `max` (number of values) |
| `email` | `EmailValidatorDto` | `max-local-length` |
| `pattern` | `PatternValidatorDto` | `pattern` (required), `error-message` |
| `options` | `OptionsValidatorDto` | `options` (required) |
| `uri` | `UriValidatorDto` | `allowedSchemes`, `allowFragment`, `requireValidUrl` |
| `iso-date` | `IsoDateValidatorDto` | - |
| `local-date` | `LocalDateValidatorDto` | - |
| `person-name-prohibited-characters` | `PersonNameProhibitedCharactersValidatorDto` | `error-message` |
| `username-prohibited-characters` | `UsernameProhibitedCharactersValidatorDto` | `error-message` |
| `up-username-not-idn-homograph` | `UpUsernameNotIdnHomographValidatorDto` | `error-message` |

This is the set of built-in validators of Keycloak 26. Keycloak accepts further validator types from
custom providers, and may add more; those are not rejected, see [Reading](#reading-lenient).

### Declaring Validators

`AttributeValidatorsDto` holds the validators of one attribute. It has the same semantics as the
Keycloak document: validators are keyed by type, so an attribute holds **at most one validator per
type**, `with()` replaces by type and declaring the same type twice is an error.

```php
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\AttributeValidatorsDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\LengthValidatorDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\PatternValidatorDto;

$validators = new AttributeValidatorsDto([
    new LengthValidatorDto(min: 3, max: 36),
    new PatternValidatorDto(pattern: '^[a-z0-9-]+$', errorMessage: 'invalid-external-id'),
]);
```

On an attribute, `withValidator()` / `withoutValidator()` return a new `AttributeDto`:

```php
$attribute = $attribute
    ->withValidator(new LengthValidatorDto(min: 3, max: 36))
    ->withoutValidator(AttributeValidatorType::PATTERN);
```

Declaring is **strict**: a typed DTO validates its own configuration in the constructor
(`min` greater than `max`, a blank `pattern`, duplicate `options`, a non-numeric bound, ...), so a
mistake fails in the application, before any request reaches Keycloak.

### Reading (lenient)

`AttributeValidatorFactory` hydrates what Keycloak returns. Reading a realm must never fail because
of configuration the library does not expect, so hydration is deliberately forgiving:

```mermaid
flowchart TD
    Entry["validations entry: type + config"] --> Known{"Type known to AttributeValidatorType?"}
    Known -- "No (custom provider, newer Keycloak)" --> Generic["AttributeValidatorDto (untyped, verbatim)"]
    Known -- "Yes" --> Fits{"Config matches the typed DTO?"}
    Fits -- "Yes" --> Typed["Typed DTO, e.g. LengthValidatorDto"]
    Fits -- "No" --> Generic
```

Either way the configuration is carried verbatim, so writing the profile document back never drops
or rewrites it. Consumers can therefore always rely on `getType()` / `getConfig()`, and additionally
use the typed getters after an `instanceof` check:

```php
$length = $attribute->getValidator(AttributeValidatorType::LENGTH);
if ($length instanceof LengthValidatorDto) {
    $max = $length->getMax(); // int|null, also when Keycloak stored the string "255"
}
```

Keycloak stores the scalar representation it was given: the Admin Console writes `"min": "3"`, while
Keycloak's own defaults are `"min": 3`. Typed DTOs keep the original representation in `getConfig()`
and only convert in the getters, so re-saving a realm never rewrites somebody else's formatting.
Configuration keys the DTO does not know are preserved too, and are readable through `getExtra()`.

### Validators in `ensureUserIdentifierAttribute`

`EnsureUserIdentifierAttributeDto::$validators` is optional and decides how much of the attribute the
application owns:

| `validators` | Attribute missing (`createIfMissing=true`) | Attribute exists |
|---|---|---|
| `null` (default) | created without validators | never touched; whoever configures the realm owns them |
| given | created with exactly those validators | declared types are written, all other types are kept |

Reconciliation is a merge by validator type, not a replacement of the whole `validations` object: a
validator an administrator configured in the Admin Console survives the next
`ensureUserIdentifierAttribute()` call. When the attribute already carries the declared
configuration, nothing is written at all, so repeated calls stay read-only.

```mermaid
flowchart TD
    Start["ensureUserIdentifierAttribute"] --> Exists{"Attribute exists?"}
    Exists -- "No" --> Create["Create with declared validators"]
    Exists -- "Yes" --> Declared{"validators declared?"}
    Declared -- "No" --> Skip["Leave validators untouched"]
    Declared -- "Yes" --> Merge["Merge declared over existing, by type"]
    Merge --> Changed{"Different from what Keycloak has?"}
    Changed -- "No" --> Skip
    Changed -- "Yes" --> Update["updateUserProfileAttribute"]
```

Because the merge keeps undeclared types, this path can add and change validators, but never remove
one. Removing is an explicit operation: `AttributeDto::withoutValidator()` plus
`updateUserProfileAttribute()`.

### Known Limitations

- **Configuration is validated structurally, not against the target server.** The typed DTOs check
  shape and bounds, not whether the Keycloak being talked to supports a given validator or option.
  A validator option that a particular Keycloak version does not know is sent as-is and silently
  ignored by the server. Making this version-aware (for example by reading the validator component
  schema from `/admin/serverinfo`) is deliberately left for a later iteration.
- **`pattern` is not compiled locally.** Keycloak uses Java `Pattern` syntax, which is not PCRE, so
  the DTO only requires a non-blank pattern; an uncompilable pattern is rejected by Keycloak when the
  document is saved.
- **Only the built-in validators of Keycloak 26 are typed.** Everything else round-trips through the
  untyped `AttributeValidatorDto`.
- **The annotation keys and input types are a hand-maintained list.** Keycloak publishes validator
  schemas through `/admin/serverinfo`, but nothing equivalent for annotations, so `AttributeAnnotation`
  and `InputType` follow the documented set of Keycloak 26 and have to be extended by hand. Until
  then, `AttributeAnnotationsDto::fromKeycloakArray()` writes a value the enums do not list.

## What The Service Manages

The workflow coordinates two different Keycloak concerns:

1. Realm user-profile configuration under `/admin/realms/{realm}/users/profile`.
2. Optional JWT exposure through an OIDC user-attribute protocol mapper in a client scope.

The service does not try to become a generic Keycloak schema editor. It manages a narrow, application-focused surface while keeping unsupported upstream fields intact.

## Service Flow

`KeycloakUserIdentifierAttributeService::ensureUserIdentifierAttribute()`:

1. Use the provided realm.
2. Read current user profile.
3. If attribute is missing:
   - throw exception when `createIfMissing=false`;
   - create attribute when `createIfMissing=true`, including declared validators.
4. If the attribute already exists and validators were declared, reconcile them
   (see [Attribute Validators](#attribute-validators)).
5. If `exposeInJwt=true`:
   - read client scopes in realm;
   - resolve target scope by name;
   - read protocol mappers from the dedicated client-scope mapper endpoint;
   - upsert protocol mapper (`oidc-usermodel-attribute-mapper`) for `user.attribute=<attributeName>`.

```mermaid
sequenceDiagram
    participant App as Application
    participant Service as KeycloakUserIdentifierAttributeService
    participant Realm as UserProfileManagementHttpClient
    participant Scope as ClientScopeManagementHttpClient
    participant KC as Keycloak

    App->>Service: ensureUserIdentifierAttribute(realm, dto)
    Service->>Realm: getUserProfile()
    Realm->>KC: GET /admin/realms/{realm}/users/profile
    KC-->>Realm: UPConfig
    Realm-->>Service: UserProfileDto

    alt attribute missing and createIfMissing=true
        Service->>Realm: createUserProfileAttribute()
        Realm->>KC: PUT /admin/realms/{realm}/users/profile
        KC-->>Realm: updated profile
    else attribute missing and createIfMissing=false
        Service-->>App: LogicException
    else attribute exists and validators declared
        Service->>Realm: updateUserProfileAttribute() (only if the merge changes something)
        Realm->>KC: PUT /admin/realms/{realm}/users/profile
        KC-->>Realm: updated profile
    end

    alt exposeInJwt=true
        Service->>Scope: getClientScopes()
        Scope->>KC: GET /admin/realms/{realm}/client-scopes
        KC-->>Scope: scope list
        Service->>Scope: getClientScopeProtocolMappers()
        Scope->>KC: GET /admin/realms/{realm}/client-scopes/{scopeId}/protocol-mappers/models
        KC-->>Scope: mapper list
        alt mapper exists
            Service->>Scope: updateClientScopeProtocolMapper()
        else mapper missing
            Service->>Scope: createClientScopeProtocolMapper()
        end
    end
```

## Decision Matrix

```mermaid
flowchart TD
    Start["ensureUserIdentifierAttribute"] --> Exists{"Attribute exists?"}
    Exists -- "No" --> Create{"createIfMissing?"}
    Create -- "No" --> Error["Throw LogicException"]
    Create -- "Yes" --> CreateAttr["Create user-profile attribute"]
    Exists -- "Yes" --> Expose{"exposeInJwt?"}
    CreateAttr --> Expose
    Expose -- "No" --> Done["Done"]
    Expose -- "Yes" --> Scope["Resolve client scope by name"]
    Scope --> Mappers["Read mapper list by dedicated endpoint"]
    Mappers --> MapperExists{"Mapper for user.attribute exists?"}
    MapperExists -- "Yes" --> Update["Update protocol mapper"]
    MapperExists -- "No" --> CreateMapper["Create protocol mapper"]
```

Practical outcomes:

- `createIfMissing=false`, `exposeInJwt=false`
  The method only validates that the attribute already exists.
- `createIfMissing=true`, `exposeInJwt=false`
  The method can bootstrap the attribute, but does not touch JWT mapping.
- `createIfMissing=false`, `exposeInJwt=true`
  The method requires the attribute to exist already and only manages mapper exposure.
- `createIfMissing=true`, `exposeInJwt=true`
  The method fully bootstraps both the attribute and its JWT exposure path.

## Permissions and Defaults

When auto-creating attribute, default payload includes:

- `permissions.view`: `admin`, `user`
- `permissions.edit`: `admin` (on an existing attribute `user` is removed from `edit` and `admin` is
  guaranteed; other entries are kept)
- no `required`, unless `requirement` is declared on `EnsureUserIdentifierAttributeDto`:
  `AttributeRequirement::optional()` or `AttributeRequirement::required($rule)`, where an empty rule means
  "always required"
- `annotations.inputType`: `text`
- `multivalued`: `false`

A required attribute that a user has no value for blocks that user's login ("Account is not fully set
up"), so declare it required only after every existing user has a value.

Example shape of `required`:

```json
{
  "required": {
    "roles": ["admin", "user"],
    "scopes": ["openid"]
  }
}
```

## Design Guarantees

### What an update replaces, and what it keeps

Realm user-profile configuration is a document API: an update reads the whole document, changes the
addressed element and writes everything back. That makes "what did the caller actually ask to
change?" a real question, answered the same way for every field of an attribute:

| In the attribute you pass | Effect on the realm's value |
|---|---|
| a value (including an empty collection) | replaces it - this is how a validator or a scope restriction is removed |
| `null` for `validators`, `required` or `selector` | kept, the caller is not managing that field |
| fields outside the model | kept, through `extra` on the attribute and inside `required`/`selector` |

So the two cases that look alike are deliberately different: `withValidators(null)` says "I do not
manage validators" and keeps the realm's, while `withValidators(new AttributeValidatorsDto())` says
"there are none" and clears them. `withoutValidator()` produces the second kind, so a removal
reaches Keycloak instead of being restored from the copy that was read first.

`required` has no "empty" value that means "not required" (an empty rule means *always* required),
so removing a rule is said on the update itself:

```php
$client->updateUserProfileAttribute(new UpdateUserProfileAttributeDto(
    realm: 'master',
    attribute: $attribute->withRequired(null),
    requirement: AttributeRequirement::optional(),     // removes the rule
));
```

`AttributeRequirement::required($rule)` there replaces the rule, keeping unknown fields of the realm's
rule; leaving `requirement` out keeps the old behavior (a `null` rule keeps the realm's).

Annotations, permissions, display name, multivalued and group are always taken from the attribute
you pass; read the attribute first and change it with the withers if you only mean to touch one.

### Lossless user-profile updates

Realm user-profile configuration behaves like a document API. The library reads the full configuration document, mutates the managed attribute, and writes the document back while preserving unknown fields. This is important because real Keycloak realms may already contain fields that the library does not model explicitly.

### Open-door schema handling

The user-profile model intentionally keeps unsupported upstream fields instead of rejecting or deleting them:

- unknown top-level user-profile fields are preserved;
- unknown attribute and group fields are preserved;
- custom permissions, annotations, and validator types are accepted and round-tripped.

This keeps the supported API surface intentionally small without closing the door to future Keycloak schema evolution.

### Dedicated source of truth for mapper existence

Mapper upsert does not depend on `protocolMappers` being embedded in a client-scope list response. The service resolves the scope by name and then reads mapper models from the dedicated `/protocol-mappers/models` endpoint before deciding between create and update.

## What The Service Intentionally Does Not Manage

- it does not attempt to expose the full Keycloak user-profile schema as a first-class builder API;
- it does not try to manage every possible protocol-mapper type;
- it does not hide all possible Keycloak race conditions across multiple concurrent application instances;
- it does not replace the transport foundation for contributors who need to extend the library with new service-level workflows.
