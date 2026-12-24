# Signing-Key Cache

Every JWT verification needs the realm's signing keys (JWKS) and its discovery document. The client
caches them so that verification is fast, puts a bounded load on Keycloak whatever tokens arrive,
and survives short Keycloak outages. Design: ADR 0008 and TDD-002 in
[keycloak-cluster/docs/architecture](https://github.com/apacheborys/keycloak-cluster/blob/main/docs/architecture/README.md).

## Rules

| Rule | Default | Configurable |
|------|---------|--------------|
| The realm's key set is cached as one entry and trusted for the TTL | 10 min | 1 min – 24 h |
| A token with an unknown `kid` refreshes the set at most once per interval per realm; inside the interval it is rejected without a request | 30 s | 1 s – TTL |
| When a refresh fails, the last good set is used for a grace period after the TTL, then verification fails closed | 1 h | 0 – 24 h (0 disables) |
| The discovery document is cached with the same refresh interval and grace; a 404 from its `jwks_uri` refetches it early | 1 h | 1 min – 24 h |

- Every refresh attempt starts the interval, whether it succeeds or fails, and whatever triggered it (expiry or an
  unknown `kid`). During an outage the client therefore retries, and logs a warning, at most once per interval per realm.
- Keycloak sends `Cache-Control: no-cache` for the JWKS and `no-store` for discovery. The client ignores those
  headers on purpose: following them would mean no cache at all.
- A key is used only if its `kid` matches, it is an RSA key, its `use` is `sig` (or absent), and its `alg` equals
  the token's `alg` (or is absent). Encryption keys and other key types in the set are never used for verification.
  Keys are built from `n`/`e`, so keys without `x5c` work. Accepted algorithms: RS256, RS384, RS512.
- A token whose `alg` is not supported is rejected before any lookup, so it never causes a request.
- Use `KeycloakJwtAcceptanceServiceInterface` (or the facade's `verifyJwt($jwt, $issuers, $audiences)`) for
  incoming tokens. It checks the issuer against your allowlist before any lookup. The low-level
  `KeycloakJwtVerificationService` takes the realm from the token's own `iss`: each new realm name costs one
  discovery request and one cache entry, so call it only for tokens whose issuer you already trust.

## Configuration

```php
use Apacheborys\KeycloakPhpClient\ValueObject\KeycloakClientConfig;
use Apacheborys\KeycloakPhpClient\ValueObject\SigningKeyCachePolicy;

$config = new KeycloakClientConfig(
    baseUrl: 'https://keycloak.example.com',
    clientRealm: 'my-realm',
    clientId: 'backend',
    clientSecret: $secret,
    signingKeyCachePolicy: new SigningKeyCachePolicy(
        jwksTtl: 600,
        refreshInterval: 30,
        staleGrace: 3600,
        discoveryTtl: 3600,
    ),
);

$httpClient = (new KeycloakHttpClientFactory())->create(
    config: $config,
    httpClient: $psr18Client,
    requestFactory: $requestFactory,
    streamFactory: $streamFactory,
    cache: $psr6Pool,   // shared across processes; see below
    logger: $logger,    // optional: refresh failures are logged at warning level
    clock: $clock,      // optional PSR-20 clock
);
```

## Choosing the cache pool

- **Pass a PSR-6 pool shared by all processes of the application** (APCu, Redis, filesystem). The refresh limit
  holds across processes only when they share the pool.
- **The pool must be private to the application.** Cached keys are trusted for verification: whoever can write
  to the pool can make the application accept tokens signed with their key. Entries are namespaced by a hash of the
  base URL and the realm.
- Without a pool, the client keeps the keys in memory for the lifetime of the client object. That helps
  long-running workers (RoadRunner, Swoole, Messenger consumers). Under PHP-FPM it lasts one request, so every
  request fetches the keys again.

## Rotation

Keycloak publishes a new key before it starts signing with it. A token signed with a new key verifies at the
latest after the refresh interval. After a key is removed from the realm, tokens signed with it stop verifying
within the TTL — or, while Keycloak is unreachable, within TTL + grace. Lower the TTL if you need removals to
take effect faster; the load on Keycloak grows by one request per realm per TTL.
