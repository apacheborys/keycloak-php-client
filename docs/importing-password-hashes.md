# Importing password hashes

A user who moves to Keycloak can keep their password: `createUser()` can take the user's existing hash in place of
the plain password. Keycloak checks the first login against that hash, then re-hashes the password into its own
algorithm, so the legacy hash is used only once per user.

Stock Keycloak cannot verify PHP or Symfony hashes. Install
[keycloak-legacy-hash](https://github.com/apacheborys/keycloak-legacy-password-hash-provider-extension) on every
Keycloak node first. Then, in the admin console, check **Server info → Provider info → password-hashing**: every id
should show `self-test: OK`.

## Build the `PasswordDto`

Use the named constructor that matches where the hash came from. Each one picks the algorithm id and the parameters
Keycloak needs, and it rejects a malformed hash with an exception at once, so a bad hash never reaches the user's
first login.

| Where the hash came from | Named constructor |
|---|---|
| `password_hash()`; Symfony `native`, `auto`, `bcrypt`, `argon2i`, `argon2id`, `sodium` | `PasswordDto::fromPhpHash($hash)`; pass `symfonyPrehash: true` when Symfony made a bcrypt hash |
| Symfony `MessageDigestPasswordHasher` (`algorithm: sha512` and similar) | `PasswordDto::symfonyMessageDigest($hash, $salt, $algorithm, $iterations, $base64)` |
| Symfony `Pbkdf2PasswordHasher` (`algorithm: pbkdf2`) | `PasswordDto::symfonyPbkdf2($hash, $salt, $algorithm, $iterations, $keyLength, $base64)` |
| Unsalted MD5, 32 hex characters | `PasswordDto::md5($hash)` |

- **Symfony hasher options.** Pass the hasher's own options. The defaults of `symfonyMessageDigest()` and
  `symfonyPbkdf2()` are the defaults of the Symfony hasher constructors.
- **Salt.** Pass the user's salt as stored, unencoded. That is the value `getSalt()` returns on a legacy Symfony
  user; pass `null` when there is none. The client base64-encodes it, because Keycloak decodes it.
- **Symfony and bcrypt.** Symfony pre-hashes bcrypt passwords longer than 72 bytes or containing a NUL byte;
  `symfonyPrehash: true` tells the provider to do the same. Leave it off for hashes made by plain `password_hash()`.

```php
use Apacheborys\KeycloakPhpClient\DTO\PasswordDto;

$keycloak->createUser($user, PasswordDto::fromPhpHash($row['password'], symfonyPrehash: true));
$keycloak->createUser($user, PasswordDto::symfonyMessageDigest($row['password'], $row['salt']));
```

## What Keycloak stores

The client sends one credential of type `password`:

- `credentialData`: `{"algorithm": "<id>", "hashIterations": n, "additionalParameters": {"<name>": ["<value>"]}}`.
  - `hashIterations` is informational.
  - `additionalParameters` carries the options the hash string does not contain: `hashAlgorithm`, `iterations`,
    `keyLength`, `encoding`, `prehash`.
- `secretData`: `{"value": "<hash>", "salt": "<base64 of the salt>"}`; there is no `salt` key when there is no salt.

The provider's ids, limits and behaviour are described in its README.
