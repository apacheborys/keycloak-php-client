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
| In the last part of each TTL, lookups refresh early with a probability rising towards the TTL | 20 % | 0 – 50 % (0 disables) |
| A lookup that finds nothing usable while another process refreshes waits for its result | 1 s | 0 – 5 s (0 disables), never longer than the refresh interval |

- Every refresh attempt starts the interval, whether it succeeds or fails, and whatever triggered it (expiry or an
  unknown `kid`). During an outage the client therefore retries, and logs a warning, at most once per interval per realm.
- **No avalanche at expiry.** Processes that share a pool would otherwise see the set expire in the same second
  and all try to refresh. Refresh ahead spreads the attempts over the end of the TTL. The first attempt wins the
  refresh marker, and the others keep using the fresh set. PSR-6 has no atomic "set if absent", so two processes
  can still occasionally refresh at the same moment. That is rare and bounded.
- **No 401s on a cold start.** Right after a deploy or a cache clear, only one process fetches. The others wait up to
  the cold-start wait for its result instead of rejecting valid tokens. Discovery and the key set are waited for
  separately, so a cold start can cost a request up to twice the wait (2 s by default). If that refresh fails, the
  waiting processes stop at once. Processes never wait when a usable set exists, including a stale one within grace.
- **Give your PSR-18 client a short timeout (2–5 s).** If Keycloak hangs instead of failing, the process holding
  the refresh waits for its HTTP timeout, and on a cold start the other requests wait too, up to the cold-start
  wait each. Set `coldStartWaitMs: 0` if you prefer an immediate rejection over waiting.
- The request that refreshes ahead pays for the fetch, once per TTL per pool. A [scheduled refresh](#scheduled-refresh-cron)
  takes even that off the request path.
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
        refreshAheadRatio: 0.2,
        coldStartWaitMs: 1000,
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
- **A PSR-16 cache works too** (Laravel's and Yii3's caches are PSR-16). `KeycloakHttpClientFactory` takes either
  and wraps a PSR-16 cache in `Cache\SimpleCachePool`. To use the same cache elsewhere as PSR-6, for example in
  keycloak-bridge-core, wrap it yourself: `new SimpleCachePool($psr16)`.
  - A cached `null` or `false` stays a hit.
  - PSR-16 guarantees only keys of up to 64 characters without `{}()/\@:`. Longer keys, keys with those characters
    and keys that start with `kc.` are stored as `kc.` + xxh128 of the key. Other keys are stored as they are.
  - `clear()` returns `false` and deletes nothing, because it would empty the application's whole cache.
  - A failing store (Redis down) is not an error: a read is a miss and a write returns `false`, with a warning
    that names the exception class only. The client then fetches from Keycloak, as with symfony/cache's adapters.
- **The pool must be private to the application.** Cached keys are trusted for verification: whoever can write
  to the pool can make the application accept tokens signed with their key. Entries are namespaced by a hash of the
  base URL and the realm.
- Without a pool, the client keeps the keys in memory for the lifetime of the client object. That helps
  long-running workers (RoadRunner, Swoole, Messenger consumers). Under PHP-FPM it lasts one request, so every
  request fetches the keys again.

## Scheduled refresh (cron)

`refreshSigningKeys($realm)` refetches discovery and the key set and stores them in the pool. Call it from a
scheduled command every TTL / 2 or more often (every 5 minutes with the default TTL). Request paths then always
find a fresh set and never ask Keycloak themselves. The call throws when Keycloak cannot be reached, so the
scheduler reports the failure. The last good set stays in the pool, and request paths keep working within
the grace period. A failed call does not start the refresh interval: when it ran before Keycloak was up
(a warm-up at deploy), the first request that needs the keys fetches them.

The command must use **the same pool as the web processes**. APCu does not share memory between the CLI and
PHP-FPM, so with APCu a scheduled refresh has no effect: use Redis, Memcached or a filesystem pool instead.

Symfony: the bundle provides `bin/console keycloak:signing-keys:refresh`. Without a framework:

```php
// bin/refresh-signing-keys.php — cron: */5 * * * * php bin/refresh-signing-keys.php
$httpClient = (new KeycloakHttpClientFactory())->create(
    config: $config,
    httpClient: $psr18Client,
    requestFactory: $requestFactory,
    streamFactory: $streamFactory,
    cache: $sharedPool,
);

$failed = false;
foreach (['my-realm'] as $realm) {
    try {
        $httpClient->refreshSigningKeys($realm);
    } catch (\Throwable $exception) {
        fwrite(STDERR, sprintf("%s: %s\n", $realm, $exception->getMessage()));
        $failed = true;
    }
}
exit($failed ? 1 : 0);
```

## Rotation

Keycloak publishes a new key before it starts signing with it. A token signed with a new key verifies at the
latest after the refresh interval. After a key is removed from the realm, tokens signed with it stop verifying
within the TTL — or, while Keycloak is unreachable, within TTL + grace. Lower the TTL if you need removals to
take effect faster; the load on Keycloak grows by one request per realm per TTL.
