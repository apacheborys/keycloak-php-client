# Changelog

All notable changes to this project are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/); the project follows
[Semantic Versioning](https://semver.org/). On `0.x` a minor release may change behavior or
public API, so `^0.1` does not pull it: upgrading is an explicit step, described below.

Design decisions behind these changes are recorded in
[keycloak-cluster/docs/architecture](https://github.com/apacheborys/keycloak-cluster/blob/main/docs/architecture/README.md)
(ADR 0003–0007).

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
  from `edit` of an existing attribute. Run ensure (or the bundle's bootstrap) once after upgrading.
  See [GHSA-9w52-vfcx-64q8](https://github.com/apacheborys/keycloak-php-client/security/advisories/GHSA-9w52-vfcx-64q8).

[0.2.0]: https://github.com/apacheborys/keycloak-php-client/compare/0.1.2...0.2.0
[0.1.2]: https://github.com/apacheborys/keycloak-php-client/compare/0.1.1...0.1.2
[0.1.1]: https://github.com/apacheborys/keycloak-php-client/compare/0.1.0...0.1.1
