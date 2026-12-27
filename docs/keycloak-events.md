# Keycloak events

Keycloak tells your application about user changes in two ways, and this library reads both:

- **Push.** The [`keycloak-event-delivery`](https://github.com/apacheborys/keycloak-event-delivery) extension
  sends each change as a signed webhook (or to SQS or Pub/Sub). Verify the signature, then parse the body.
- **Pull.** `KeycloakEventFeed` reads Keycloak's own stored events through the Admin API, from a cursor. Use it to
  catch up after the application was down for longer than the extension retries (about 3 days).

Both give the same typed events, with the same ids: Keycloak's own event ids. Deduplicate on the id when you use
both. In a Symfony application the bundle does all of this for you (a route, and a catch-up command).

## Events

Every event is an envelope v1 ([schema](https://github.com/apacheborys/keycloak-event-delivery/blob/main/docs/envelope-v1.json)).
It carries ids and field names only, never values: read current values from the Admin API when you need them.

| Class (`Apacheborys\KeycloakPhpClient\Event\…`) | `getType()` | When |
|---|---|---|
| `UserCreated` | `user.created` | registration, or created by an administrator |
| `UserUpdated` | `user.updated` | profile changed; `getChanges()` names the fields when the user changed them |
| `UserEmailChanged` | `user.email_changed` | the user changed their email |
| `UserEmailVerified` | `user.email_verified` | the user verified their email |
| `UserPasswordChanged` | `user.password_changed` | password changed, or reset by an administrator |
| `UserDeleted` | `user.deleted` | account deleted |
| `UserRolesChanged` | `user.roles_changed` | a realm or client role granted or taken away |
| `UserGroupsChanged` | `user.groups_changed` | joined or left a group |
| `UserLocked` | `user.locked` | brute-force protection disabled the user |
| `UnknownKeycloakEvent` | anything else | a type newer than this library: ignore it, or upgrade |

All of them extend `KeycloakEvent`: `getId()`, `getRealm()`, `getOccurredAt()` (UTC, milliseconds),
`getUserId()` (null only if Keycloak gave none), and `getOrigin()` (user or admin event, and Keycloak's own type
name, for debugging). Handlers must be idempotent: an event can arrive more than once.

## Receiving webhooks

```php
use Apacheborys\KeycloakPhpClient\Event\EnvelopeException;
use Apacheborys\KeycloakPhpClient\Event\EnvelopeParser;
use Apacheborys\KeycloakPhpClient\Webhook\WebhookSignatureException;
use Apacheborys\KeycloakPhpClient\Webhook\WebhookSignatureVerifier;

$body = (string) $request->getBody();
try {
    // The current secret and, during a rotation, the previous one.
    new WebhookSignatureVerifier()->verify(
        $body,
        $request->getHeaderLine(WebhookSignatureVerifier::HEADER) ?: null,
        [$currentSecret, $previousSecret],
    );
    $event = new EnvelopeParser()->parse($body);
} catch (WebhookSignatureException $e) {
    // 401. $e->getReason(): malformed, expired, from_the_future or mismatch.
} catch (EnvelopeException $e) {
    // 400: not an envelope this version reads. Keycloak marks it dead and does not retry.
}

// Deduplicate on $event->getId(), handle it, then answer 2xx. Answer 5xx to have Keycloak retry.
```

- The header is `X-Keycloak-Signature: t=<unix seconds>,v1=<hex HMAC-SHA256(secret, t + "." + body)>`. Verify
  the raw body, before any JSON decoding.
- The replay window is 300 seconds either way by default (`new WebhookSignatureVerifier($clock, 120)` to change
  it). Keep the server clock in sync.
- The verifier and the extension are checked against the same
  [signature vectors](https://github.com/apacheborys/keycloak-event-delivery/blob/main/docs/signature-vectors.json).
- The same parser reads the body of SQS and Pub/Sub messages: those come without a signature, so trust the queue's
  own access control instead.

## Catching up from Keycloak's stored events

```php
use Apacheborys\KeycloakPhpClient\Event\EventFeedCursor;
use Apacheborys\KeycloakPhpClient\Event\EventFeedUnsupportedException;
use Apacheborys\KeycloakPhpClient\Event\KeycloakEventFeed;
use Apacheborys\KeycloakPhpClient\Http\KeycloakHttpClientFactory;

$feed = new KeycloakEventFeed(
    new KeycloakHttpClientFactory()->createEventStoreHttpClient($config, $httpClient, $requestFactory, $streamFactory),
);

$cursor = $stored === null ? EventFeedCursor::since(new DateTimeImmutable()) : EventFeedCursor::fromArray($stored);
do {
    $page = $feed->read('my-realm', $cursor);
    foreach ($page->getEvents() as $event) {
        // the same deduplication and handling as for webhooks
    }
    $cursor = $page->getCursor();
    $store->save($cursor->toArray()); // after the events are handled
} while ($page->hasMore());
```

- Each read starts 60 seconds before the cursor, because a change can commit after newer ones were stored, and
  skips the ids it already gave. A change that commits later than that is missed: the full reconcile (walking all
  users) covers it. Change the overlap with the constructor's second argument.
- A read returns at most 500 new stored events of each kind (user, admin); `hasMore()` says to read again.
- The cursor holds a time and the ids read in the overlap, nothing personal. Store it after handling the events, so
  a crash replays rather than loses them.

### What Keycloak needs

- **Keycloak 26.8 or later.** The feed needs event ids, a millisecond `dateFrom` and `direction=asc`. Keycloak 26.0
  has none of these and the feed throws `EventFeedUnsupportedException` there: use the full reconcile instead.
  (Checked on 26.0.5 and 26.8.4; versions in between were not checked.)
- **Event storage on in the realm**, for user and admin events (Realm settings → Events), with:
  - the saved user event types narrowed to the ones the table maps (`REGISTER`, `UPDATE_PROFILE`, `UPDATE_EMAIL`,
    `VERIFY_EMAIL`, `UPDATE_PASSWORD`, `UPDATE_CREDENTIAL`, `DELETE_ACCOUNT`,
    `USER_DISABLED_BY_TEMPORARY_LOCKOUT`, `USER_DISABLED_BY_PERMANENT_LOCKOUT`), so logins do not fill the table;
  - an expiration longer than the longest outage you want to cover; seven days is a reasonable start. It is also
    the realm's audit retention, so choose it with whoever owns that;
  - "Include representation" off for admin events.
- **A client of its own** with a service account that holds only the `realm-management` role `view-events`, plus
  the default client scope `kc-admin-api` on Keycloak 26.8 (without it the Admin API answers 401).

`view-events` lets that client read every stored event of the realm, with IP addresses, usernames and, for
profile updates, old and new values. `StoredEventMapper` keeps only ids, type names and changed field names, and
the library logs and stores nothing else, but the credentials themselves can read that data: keep them as you
would an administrator's.

The mapping from Keycloak's events to envelope types is the extension's table; both are checked against the same
[mapping vectors](https://github.com/apacheborys/keycloak-event-delivery/blob/main/docs/mapping-vectors.json), so an
event read back here looks exactly like the one pushed.
