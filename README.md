# Keycloak PHP Client

Framework-agnostic PHP 8.4+ client for moving an application's users into Keycloak and accepting Keycloak JWTs:
user and role sync, user-profile attributes, OIDC login, JWT verification with cached signing keys.

## Quickstart

Not on Packagist yet; the credentials are those of the [demo stand](https://github.com/apacheborys/keycloak-cluster).

```bash
composer config repositories.keycloak-php-client \
  '{"type": "vcs", "url": "https://github.com/apacheborys/keycloak-php-client", "no-api": true}'
composer require apacheborys/keycloak-php-client guzzlehttp/guzzle
```

```php
<?php
use Apacheborys\KeycloakPhpClient\{Http\KeycloakHttpClientFactory, Service\KeycloakServiceFactory};
use Apacheborys\KeycloakPhpClient\{ValueObject\KeycloakClientConfig, DTO\Request\User\SearchUsersDto};
require 'vendor/autoload.php';

$config = new KeycloakClientConfig('http://localhost:8080', 'demo', 'backend', 'local-demo-secret-not-for-production');
$psr17 = new GuzzleHttp\Psr7\HttpFactory();
$http = (new KeycloakHttpClientFactory())->create($config, new GuzzleHttp\Client(), $psr17, $psr17);
$keycloak = (new KeycloakServiceFactory())->create(httpClient: $http, mappers: []);
foreach ($keycloak->searchUsers(new SearchUsersDto(realm: 'demo')) as $user) {
    echo $user->getUsername(), PHP_EOL;
}
```

## Next steps

[Create your own client and its permissions](docs/keycloak-api-client-setup.md), then
[map your local users](docs/local-user-mapping.md) and pass a [cache pool](docs/signing-key-cache.md) for JWT
verification. In a Symfony application use [`symfony-keycloak-bundle`](https://github.com/apacheborys/symfony-keycloak-bundle).
Before production, read the [operating rules](https://github.com/apacheborys/keycloak-cluster/blob/main/docs/stack.md): TLS for `base_url`, verified JWTs stay valid
until they expire, no password changes between hash import and cut-over.

## Documentation

Everything else is in [`docs/`](docs/README.md):

- [Keycloak API client setup](docs/keycloak-api-client-setup.md): the confidential client and its service-account
  roles.
- [Architecture](docs/architecture.md): layers, factories, the service facade, patterns.
- [Local user mapping](docs/local-user-mapping.md): `KeycloakUserInterface`, mappers, how the target Keycloak user
  is resolved, role sync.
- [Service layer](docs/service-layer.md): the application-facing API (`KeycloakServiceInterface`) and JWT
  acceptance with issuer and audience allowlists.
- [Importing password hashes](docs/importing-password-hashes.md): moving users with their PHP or Symfony password
  hashes, so they keep their passwords.
- [HTTP layer](docs/http-layer.md): transport clients, typed exceptions and their safe diagnostic context.
- [Keycloak events](docs/keycloak-events.md): verifying and parsing webhooks from `keycloak-event-delivery`, and
  catching up from Keycloak's stored events.
- [Signing-key cache](docs/signing-key-cache.md): caching keys and discovery, choosing a pool, warm-up and refresh.
- [Client credentials token flow](docs/client-credentials-token-flow.md),
  [user-profile attributes](docs/user-profile-attributes.md) (the identifier attribute and its JWT claim),
  [client scopes and mappers](docs/client-scopes-and-mappers.md), [DTO layout](docs/dto-layout.md).
- [Testing and quality](docs/testing-and-quality.md) and [E2E tests against a real Keycloak](docs/e2e-testing.md).

Changes and upgrade notes: [`CHANGELOG.md`](CHANGELOG.md). Design decisions (ADRs) for this library and its Symfony
bundle: [keycloak-cluster/docs/architecture](https://github.com/apacheborys/keycloak-cluster/blob/main/docs/architecture/README.md).

## Development

```bash
composer install
composer check    # code style, PHPStan, Rector (dry-run), PHPUnit
composer cs:fix   # apply the code style (PHP 8.4 or 8.5)
composer test:e2e   # optional, against a real Keycloak; see docs/e2e-testing.md
```

## License

MIT. See [LICENSE](LICENSE).
