<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\ValueObject;

/**
 * Algorithm ids of the keycloak-legacy-hash provider (keycloak-cluster ADR 0011). Build credentials with the
 * PasswordDto named constructors, which pick the id and validate the hash.
 */
enum HashAlgorithm: string
{
    /** PHC `$argon2i$` / `$argon2id$` from password_hash() and Symfony's native, sodium and auto hashers. */
    case PHP_ARGON2 = 'php-argon2';

    /** `$2y$` / `$2a$` / `$2b$` from password_hash() and Symfony's native, auto and bcrypt hashers. */
    case PHP_BCRYPT = 'php-bcrypt';

    /** Symfony's MessageDigestPasswordHasher (`algorithm: sha512` and the like). */
    case SYMFONY_MESSAGE_DIGEST = 'symfony-message-digest';

    /** Symfony's Pbkdf2PasswordHasher (`algorithm: pbkdf2`). */
    case SYMFONY_PBKDF2 = 'symfony-pbkdf2';

    /** 32 hex characters of unsalted MD5. */
    case MD5 = 'md5';

    /** @deprecated since 0.5, use PHP_BCRYPT (PasswordDto::fromPhpHash()); still verifies as an alias */
    case BCRYPT = 'bcrypt';

    /** @deprecated since 0.5, use PHP_ARGON2 (PasswordDto::fromPhpHash()); still verifies as an alias */
    case ARGON = 'argon';
}
