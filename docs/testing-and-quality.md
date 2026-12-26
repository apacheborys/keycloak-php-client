# Testing and Quality

## Test Types

- DTO unit tests (`tests/DTO/*`)
- Service unit tests (`tests/Service/*`)
- HTTP facade tests (`tests/Http/*`)
- Internal HTTP integration-like tests with mock server (`tests/Http/Internal/*`)
- OIDC behavior checks (`tests/Oidc/*`)
- Optional E2E tests against a real Keycloak (`tests/E2E/*`, separate `e2e` suite; see [E2E Testing](e2e-testing.md))

Why the test suite is layered this way:

- DTO tests protect parsing and serialization contracts;
- service tests protect orchestration and branching decisions;
- HTTP facade tests protect delegation wiring;
- internal HTTP integration-like tests protect request shape and endpoint mapping without needing a live Keycloak instance.

DTO tests mirror the source layout:

- `tests/DTO/Request/User/*`, `Role/*`, `ClientScope/*`, `Realm/UserProfile/*`, `Oidc/*`
- `tests/DTO/Response/Oidc/*`
- `tests/DTO/Response/Realm/*`
- root-level shared DTO tests such as `PasswordDtoTest.php` and `RoleDtoTest.php`

## Commands

Run all checks:

```bash
composer check
```

`composer test` runs only the default `unit` suite. Run the optional real-Keycloak suite explicitly:

```bash
composer test:e2e
```

`composer check` runs, in order: `cs:check` (PHP CS Fixer with PER-CS 2.0, then PHP_CodeSniffer for line length,
PSR-1 and debug functions), `phpstan` (level max with strict and deprecation rules, no baseline), `rector`
(dry run), `deps:check` (validate, normalize, audit, unused and shadow dependencies) and `test`.

Run separately:

```bash
composer cs:check        # composer cs:fix applies the style
composer phpstan
composer rector
composer deps:check
composer test
composer test:coverage   # line-coverage floor (pcov), only goes up
composer test:mutation   # mutation score floor (Infection) on the security-critical code, only goes up
```

Direct PHPUnit run (with deprecation output):

```bash
./vendor/bin/phpunit --display-phpunit-deprecations
```

Notes:

- some internal HTTP tests may be skipped when the local mock server is unavailable in the current environment;
- in constrained environments, `phpstan` may need an explicit memory limit, for example `php -d memory_limit=512M vendor/bin/phpstan analyse -c phpstan.neon --debug`.
