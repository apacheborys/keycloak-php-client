<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Tests\Entity;

use Apacheborys\KeycloakPhpClient\Entity\JsonWebToken;
use Apacheborys\KeycloakPhpClient\Entity\JwtPayload;
use Apacheborys\KeycloakPhpClient\Tests\Support\JwtTestFactory;
use Assert\InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class JwtPayloadTest extends TestCase
{
    public function testProvidesAccessToCustomClaimsByKey(): void
    {
        $token = JsonWebToken::fromRawToken(
            JwtTestFactory::buildJwtToken(
                payloadOverrides: [
                    'external_user_id' => 'some-external-user-id',
                    'name' => 'Oleg Petrenko',
                ],
            ),
        );
        $payload = $token->getPayload();

        self::assertTrue($payload->hasClaim('external_user_id'));
        self::assertSame('some-external-user-id', $payload->getClaim('external_user_id'));
        self::assertSame('Oleg Petrenko', $payload->getClaim('name'));
        self::assertNull($payload->getClaim('missing_claim'));
        self::assertArrayHasKey('external_user_id', $payload->getClaims());
    }

    public function testReturnsAdditionalClaimsThatAreNotMappedToDedicatedGetters(): void
    {
        $token = JsonWebToken::fromRawToken(
            JwtTestFactory::buildJwtToken(
                payloadOverrides: [
                    'external_user_id' => 'some-external-user-id',
                    'external_user_id_test' => 'some-external-user-id',
                    'name' => 'Oleg Petrenko',
                ],
            ),
        );

        self::assertSame(
            [
                'external_user_id' => 'some-external-user-id',
                'external_user_id_test' => 'some-external-user-id',
                'name' => 'Oleg Petrenko',
            ],
            $token->getPayload()->getAdditionalClaims(),
        );
    }

    /**
     * Keycloak 26.8 prefixes the token id with the grant type, e.g. "trrtcc:<uuid>" for client credentials;
     * RFC 7519 §4.1.7 makes `jti` an opaque, case-sensitive string.
     */
    public function testAcceptsANonUuidTokenId(): void
    {
        $token = JsonWebToken::fromRawToken(
            JwtTestFactory::buildJwtToken(payloadOverrides: ['jti' => 'trrtcc:eda88aed-dd73-161f-5fc5-38653018fee9']),
        );

        self::assertSame('trrtcc:eda88aed-dd73-161f-5fc5-38653018fee9', $token->getPayload()->getJti());
    }

    public function testRejectsAnEmptyTokenId(): void
    {
        $this->expectException(InvalidArgumentException::class);

        JsonWebToken::fromRawToken(JwtTestFactory::buildJwtToken(payloadOverrides: ['jti' => '']));
    }

    public function testKeepsTheRolesOfEveryClient(): void
    {
        $token = JsonWebToken::fromRawToken(JwtTestFactory::buildJwtToken());

        self::assertSame(
            ['backend' => ['roles' => ['role']], 'account' => ['roles' => ['role']]],
            $token->getPayload()->getResourceAccess(),
        );
        self::assertSame(['roles' => ['role']], $token->getPayload()->getRealmAccess());
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function malformedClaims(): iterable
    {
        yield 'realm role is not a string' => [['realm_access' => ['roles' => ['role', 7]]]];
        yield 'client role is not a string' => [['resource_access' => ['account' => ['roles' => [['x']]]]]];
        yield 'client entry has no roles' => [
            ['resource_access' => ['account' => ['roles' => []], 'backend' => ['scopes' => []]]],
        ];
        yield 'client id is not a string' => [['client_id' => 42]];
        yield 'client host is not a string' => [['clientHost' => ['127.0.0.1']]];
        yield 'client address is not a string' => [['clientAddress' => false]];
        yield 'subject is not a string' => [['sub' => 92]];
    }

    /**
     * @param array<string, mixed> $overrides
     */
    #[DataProvider('malformedClaims')]
    public function testRejectsAMalformedClaimWithAnAssertionError(array $overrides): void
    {
        $this->expectException(InvalidArgumentException::class);

        JsonWebToken::fromRawToken(JwtTestFactory::buildJwtToken(payloadOverrides: $overrides));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function requiredClaims(): iterable
    {
        $required = ['exp', 'iat', 'jti', 'iss', 'aud', 'sub', 'typ', 'azp', 'acr'];
        foreach ([...$required, 'scope', 'email_verified', 'preferred_username'] as $claim) {
            yield $claim => [$claim];
        }
    }

    #[DataProvider('requiredClaims')]
    public function testNamesAMissingRequiredClaim(string $claim): void
    {
        $data = self::claims();
        unset($data[$claim]);

        self::assertRejectedAt($claim, $data, sprintf('The required claim "%s" is missing.', $claim));
    }

    /**
     * @return iterable<string, array{string, mixed, string}>
     */
    public static function wronglyTypedClaims(): iterable
    {
        yield 'exp is a string' => ['exp', '1767225600', 'exp'];
        yield 'exp is zero' => ['exp', 0, 'exp'];
        yield 'iat is a float' => ['iat', 1.5, 'iat'];
        yield 'iat is zero' => ['iat', 0, 'iat'];
        yield 'jti is blank' => ['jti', ' ', 'jti'];
        yield 'jti is a number' => ['jti', 42, 'jti'];
        yield 'iss is not a URL' => ['iss', 'master', 'iss'];
        yield 'iss is a list' => ['iss', ['http://localhost:8080/realms/master'], 'iss'];
        yield 'aud is blank' => ['aud', ' ', 'aud'];
        yield 'aud is empty' => ['aud', [], 'aud'];
        yield 'aud is a map' => ['aud', ['a' => 'account'], 'aud'];
        yield 'aud holds a number' => ['aud', ['account', 7], 'aud'];
        yield 'sub is not a UUID' => ['sub', 'f:ldap:42', 'sub'];
        yield 'typ is blank' => ['typ', '', 'typ'];
        yield 'typ is a number' => ['typ', 1, 'typ'];
        yield 'azp is blank' => ['azp', ' ', 'azp'];
        yield 'azp is a list' => ['azp', ['backend'], 'azp'];
        yield 'acr is not numeric' => ['acr', 'gold', 'acr'];
        yield 'realm_access is a list of roles' => ['realm_access', ['role'], 'realm_access'];
        yield 'realm_access roles is a string' => ['realm_access', ['roles' => 'role'], 'realm_access.roles'];
        yield 'resource_access is a string' => ['resource_access', 'account', 'resource_access'];
        yield 'resource_access has an empty client' => [
            'resource_access',
            ['account' => ['roles' => []], '' => ['roles' => []]],
            'resource_access',
        ];
        yield 'a client role is not a string' => [
            'resource_access',
            ['account' => ['roles' => []], 'backend' => ['roles' => [7]]],
            'resource_access.backend.roles',
        ];
        yield 'a client has no roles' => [
            'resource_access',
            ['account' => ['roles' => []], 'backend' => []],
            'resource_access.backend',
        ];
        yield 'a realm role is not a string' => ['realm_access', ['roles' => [false]], 'realm_access.roles'];
        yield 'scope is a list' => ['scope', ['email'], 'scope'];
        yield 'email_verified is a string' => ['email_verified', 'true', 'email_verified'];
        yield 'preferred_username is blank' => ['preferred_username', ' ', 'preferred_username'];
        yield 'clientHost is a number' => ['clientHost', 127, 'clientHost'];
        yield 'clientAddress is a bool' => ['clientAddress', false, 'clientAddress'];
        yield 'client_id is a number' => ['client_id', 42, 'client_id'];
    }

    #[DataProvider('wronglyTypedClaims')]
    public function testNamesAMalformedClaim(string $claim, mixed $value, string $path): void
    {
        self::assertRejectedAt($path, [...self::claims(), $claim => $value]);
    }

    public function testRejectsAnEmptyClaimName(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Claim names must be non-empty strings.');

        JwtPayload::fromArray([...self::claims(), '' => 'x']);
    }

    /**
     * An SSO-cookie login has `acr` "0" (Keycloak's level of assurance for a re-used session).
     */
    public function testAcceptsTheZeroLevelOfAssuranceAndOptionalClientClaimsLeftOut(): void
    {
        $data = [...self::claims(), 'acr' => '0', 'aud' => 'account'];
        unset($data['clientHost'], $data['clientAddress'], $data['client_id']);

        $payload = JwtPayload::fromArray($data);

        self::assertSame(0, $payload->getAcr());
        self::assertSame(['account'], $payload->getAud());
        self::assertSame('', $payload->getClientHost());
        self::assertSame('', $payload->getClientAddress());
        self::assertSame('', $payload->getClientId());
    }

    /**
     * A realm without default roles issues tokens without realm_access, resource_access or the `account` client.
     */
    public function testATokenWithoutRoleClaimsHasNoRoles(): void
    {
        $data = self::claims();
        unset($data['realm_access'], $data['resource_access']);

        $payload = JwtPayload::fromArray($data);

        self::assertSame(['roles' => []], $payload->getRealmAccess());
        self::assertSame([], $payload->getResourceAccess());
    }

    public function testResourceAccessNeedsNoAccountClient(): void
    {
        $payload = JwtPayload::fromArray([...self::claims(), 'resource_access' => ['backend' => ['roles' => ['r']]]]);

        self::assertSame(['backend' => ['roles' => ['r']]], $payload->getResourceAccess());
    }

    public function testMapsEveryClaimToItsGetter(): void
    {
        $payload = JwtPayload::fromArray([...self::claims(), 'acr' => '2']);

        self::assertSame(1767229200, $payload->getExp()->getTimestamp());
        self::assertSame(1767225600, $payload->getIat()->getTimestamp());
        self::assertSame('f9b4b801-bb78-4167-be60-b42d453332e7', $payload->getJti());
        self::assertSame('http://localhost:8080/realms/master', $payload->getIss());
        self::assertSame('92a372d5-c338-4e77-a1b3-08771241036e', $payload->getSub()->toString());
        self::assertSame('Bearer', $payload->getTyp());
        self::assertSame('backend', $payload->getAzp());
        self::assertSame(2, $payload->getAcr());
        self::assertSame('email profile', $payload->getScope());
        self::assertTrue($payload->isEmailVerified());
        self::assertSame('user@example.com', $payload->getPreferredUsername());
        self::assertSame('10.0.0.1', $payload->getClientHost());
        self::assertSame('10.0.0.2', $payload->getClientAddress());
        self::assertSame('backend', $payload->getClientId());
    }

    /**
     * @return array<string, mixed>
     */
    private static function claims(): array
    {
        return [
            'exp' => 1767229200,
            'iat' => 1767225600,
            'jti' => 'f9b4b801-bb78-4167-be60-b42d453332e7',
            'iss' => 'http://localhost:8080/realms/master',
            'aud' => ['account'],
            'sub' => '92a372d5-c338-4e77-a1b3-08771241036e',
            'typ' => 'Bearer',
            'azp' => 'backend',
            'acr' => 1,
            'realm_access' => ['roles' => ['role']],
            'resource_access' => ['backend' => ['roles' => ['role']], 'account' => ['roles' => ['role']]],
            'scope' => 'email profile',
            'email_verified' => true,
            'clientHost' => '10.0.0.1',
            'preferred_username' => 'user@example.com',
            'clientAddress' => '10.0.0.2',
            'client_id' => 'backend',
        ];
    }

    /**
     * @param array<mixed> $data
     */
    private static function assertRejectedAt(string $path, array $data, ?string $message = null): void
    {
        try {
            JwtPayload::fromArray($data);
        } catch (InvalidArgumentException $exception) {
            self::assertSame($path, $exception->getPropertyPath());
            if ($message !== null) {
                self::assertSame($message, $exception->getMessage());
            }

            return;
        }

        self::fail(sprintf('A payload with a bad "%s" claim was accepted.', $path));
    }
}
