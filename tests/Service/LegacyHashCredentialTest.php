<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Tests\Service;

use Apacheborys\KeycloakPhpClient\DTO\PasswordDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Oidc\OidcTokenRequestDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\CreateUserDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\CreateUserProfileDto;
use Apacheborys\KeycloakPhpClient\Entity\KeycloakUser;
use Apacheborys\KeycloakPhpClient\Http\Test\TestKeycloakHttpClient;
use Apacheborys\KeycloakPhpClient\Service\KeycloakServiceFactory;
use Apacheborys\KeycloakPhpClient\Tests\Service\Fixtures\ServiceTestMapper;
use Apacheborys\KeycloakPhpClient\Tests\Service\Fixtures\ServiceTestUser;
use Apacheborys\KeycloakPhpClient\ValueObject\HashAlgorithm;
use Apacheborys\KeycloakPhpClient\ValueObject\OidcGrantType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The credential a PasswordDto becomes must equal the one the extension's vectors verify (keycloak-cluster TDD-003
 * §4.6): the vectors below are copied from keycloak-legacy-hash src/test/resources/vectors.json, hashes made by real
 * PHP 8.4 and Symfony 8.2.
 */
final class LegacyHashCredentialTest extends TestCase
{
    /**
     * @return iterable<string, array{callable(): PasswordDto, array<string, mixed>, array<string, string>}>
     */
    public static function vectors(): iterable
    {
        yield 'php-argon2' => [
            static fn(): PasswordDto => PasswordDto::fromPhpHash('$argon2id$v=19$m=1024,t=1,p=1$WTF5UE5tZ2dVMFlMdlQuNw$bd1zhtywNxoLr7fX/h77A7x1NtoMBhnEohyZ+k0P/Q4'),
            ['algorithm' => 'php-argon2', 'hashIterations' => 1],
            ['value' => '$argon2id$v=19$m=1024,t=1,p=1$WTF5UE5tZ2dVMFlMdlQuNw$bd1zhtywNxoLr7fX/h77A7x1NtoMBhnEohyZ+k0P/Q4'],
        ];
        yield 'php-bcrypt with the Symfony pre-hash' => [
            static fn(): PasswordDto => PasswordDto::fromPhpHash('$2y$04$kg9PyNJ3MW44qtI4AKAyCuUiT2gNRdRiHV8LhIlGe0hj2FmPb/pmq', symfonyPrehash: true),
            ['algorithm' => 'php-bcrypt', 'hashIterations' => 4, 'additionalParameters' => ['prehash' => ['symfony-sha512']]],
            ['value' => '$2y$04$kg9PyNJ3MW44qtI4AKAyCuUiT2gNRdRiHV8LhIlGe0hj2FmPb/pmq'],
        ];
        yield 'symfony-message-digest, Symfony defaults' => [
            static fn(): PasswordDto => PasswordDto::symfonyMessageDigest('uMpd6NlMNM9isgxSIPKpL6qHAK2sXLRt2uCoq/klxxQP0j2eqcp10hfHqeQUHZ2qtcZ+4rS2YtJ5NPHSDvPQIA==', 'p3pp3r-S4lt'),
            [
                'algorithm' => 'symfony-message-digest',
                'hashIterations' => 5000,
                'additionalParameters' => ['hashAlgorithm' => ['sha512'], 'encoding' => ['base64'], 'iterations' => ['5000']],
            ],
            ['value' => 'uMpd6NlMNM9isgxSIPKpL6qHAK2sXLRt2uCoq/klxxQP0j2eqcp10hfHqeQUHZ2qtcZ+4rS2YtJ5NPHSDvPQIA==', 'salt' => 'cDNwcDNyLVM0bHQ='],
        ];
        yield 'symfony-message-digest, unicode salt' => [
            static fn(): PasswordDto => PasswordDto::symfonyMessageDigest('xmeBoEG7stB9lJxs0E9bmJgs7AJ91e1TVD2/wX+0ycM=', 'соль-ü', algorithm: 'sha256'),
            [
                'algorithm' => 'symfony-message-digest',
                'hashIterations' => 5000,
                'additionalParameters' => ['hashAlgorithm' => ['sha256'], 'encoding' => ['base64'], 'iterations' => ['5000']],
            ],
            ['value' => 'xmeBoEG7stB9lJxs0E9bmJgs7AJ91e1TVD2/wX+0ycM=', 'salt' => '0YHQvtC70Ywtw7w='],
        ];
        yield 'symfony-message-digest, hex, unsalted' => [
            static fn(): PasswordDto => PasswordDto::symfonyMessageDigest(
                'be5ef7679d88ab9a9045f6267e55f5e5784b4b8cd764b5cd855a5244f91c626953cd46c43d7668873fd6efbd3b221249315580031963472a078781fe046e62ae',
                null,
                iterations: 1,
                base64: false,
            ),
            [
                'algorithm' => 'symfony-message-digest',
                'hashIterations' => 1,
                'additionalParameters' => ['hashAlgorithm' => ['sha512'], 'encoding' => ['hex'], 'iterations' => ['1']],
            ],
            ['value' => 'be5ef7679d88ab9a9045f6267e55f5e5784b4b8cd764b5cd855a5244f91c626953cd46c43d7668873fd6efbd3b221249315580031963472a078781fe046e62ae'],
        ];
        yield 'symfony-pbkdf2, Symfony defaults' => [
            static fn(): PasswordDto => PasswordDto::symfonyPbkdf2('bFnJ+XiAA3zFzePxbmJEy6eT6JIHBzOsYO9zIAuMwlKTxHn+x4NQmQ==', 'p3pp3r-S4lt'),
            [
                'algorithm' => 'symfony-pbkdf2',
                'hashIterations' => 1000,
                'additionalParameters' => [
                    'hashAlgorithm' => ['sha512'], 'encoding' => ['base64'], 'iterations' => ['1000'], 'keyLength' => ['40'],
                ],
            ],
            ['value' => 'bFnJ+XiAA3zFzePxbmJEy6eT6JIHBzOsYO9zIAuMwlKTxHn+x4NQmQ==', 'salt' => 'cDNwcDNyLVM0bHQ='],
        ];
        yield 'md5' => [
            static fn(): PasswordDto => PasswordDto::md5('9cc2ae8a1ba7a93da39b46fc1019c481'),
            ['algorithm' => 'md5', 'hashIterations' => 1],
            ['value' => '9cc2ae8a1ba7a93da39b46fc1019c481'],
        ];
        yield 'deprecated bcrypt case with an empty salt (0.4 shape)' => [
            static fn(): PasswordDto => new PasswordDto(
                hashedPassword: '$2y$04$MBoTsna5DQOpC6EFVO70ueTbGaV3x.UG/KHZRBCk7.V4e21YyW4MO',
                // @phpstan-ignore classConstant.deprecated (the deprecated alias must keep working)
                hashAlgorithm: HashAlgorithm::BCRYPT,
                hashIterations: 4,
                hashSalt: '',
            ),
            ['algorithm' => 'bcrypt', 'hashIterations' => 4],
            ['value' => '$2y$04$MBoTsna5DQOpC6EFVO70ueTbGaV3x.UG/KHZRBCk7.V4e21YyW4MO'],
        ];
    }

    /**
     * @param callable(): PasswordDto  $password
     * @param array<string, mixed>     $credentialData
     * @param array<string, string>    $secretData
     */
    #[DataProvider('vectors')]
    public function testCredentialMatchesTheExtensionVector(callable $password, array $credentialData, array $secretData): void
    {
        $credential = $this->createUserAndCaptureCredential($password());

        self::assertSame('password', $credential['type']);
        // Strict: the extension reads additionalParameters as lists of strings, so 5000 and "5000" differ.
        self::assertSame(
            self::canonical($credentialData),
            self::canonical(json_decode($credential['credentialData'], true, flags: JSON_THROW_ON_ERROR)),
        );
        self::assertSame($secretData, json_decode($credential['secretData'], true, flags: JSON_THROW_ON_ERROR));
    }

    public function testCountsOneIterationWhenTheHashDoesNotSayHowMany(): void
    {
        $credential = $this->createUserAndCaptureCredential(new PasswordDto(
            hashedPassword: '$2y$04$MBoTsna5DQOpC6EFVO70ueTbGaV3x.UG/KHZRBCk7.V4e21YyW4MO',
            hashAlgorithm: HashAlgorithm::PHP_BCRYPT,
        ));

        self::assertSame(
            ['algorithm' => 'php-bcrypt', 'hashIterations' => 1],
            json_decode($credential['credentialData'], true, flags: JSON_THROW_ON_ERROR),
        );
    }

    /**
     * Key order carries no meaning in JSON objects; values and their types do.
     */
    private static function canonical(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (!array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::canonical(...), $value);
    }

    /**
     * @return array{type: string, credentialData: string, secretData: string}
     */
    private function createUserAndCaptureCredential(PasswordDto $password): array
    {
        $httpClient = new TestKeycloakHttpClient();
        $profile = new CreateUserProfileDto(
            username: 'user@example.com',
            email: 'user@example.com',
            emailVerified: true,
            enabled: true,
            firstName: 'User',
            lastName: 'Example',
            realm: 'master',
        );
        $login = new OidcTokenRequestDto(
            realm: 'master',
            clientId: 'backend',
            clientSecret: 'secret',
            username: 'user@example.com',
            password: 'secret',
            grantType: OidcGrantType::PASSWORD,
        );
        $created = KeycloakUser::fromArray([
            'id' => '92a372d5-c338-4e77-a1b3-08771241036e',
            'username' => 'user@example.com',
            'createdTimestamp' => 1_700_000_000_000,
        ]);
        $httpClient->queueResult('createUser', null);
        $httpClient->queueResult('getUsers', [$created]);
        $httpClient->queueResult('getRoles', []);
        $httpClient->queueResult('getUserById', $created);

        (new KeycloakServiceFactory())
            ->create(httpClient: $httpClient, mappers: [new ServiceTestMapper($profile, $login)])
            ->createUser(new ServiceTestUser('92a372d5-c338-4e77-a1b3-08771241036e'), $password);

        $methods = array_column($httpClient->getCalls(), 'method');
        self::assertNotContains('resetPassword', $methods, 'a hash is imported, never set as a plain password');
        $index = array_search('createUser', $methods, true);
        self::assertIsInt($index);
        $dto = $httpClient->getCalls()[$index]['args'][0];
        self::assertInstanceOf(CreateUserDto::class, $dto);
        $credentials = $dto->toArray()['credentials'] ?? [];
        self::assertIsArray($credentials);
        self::assertCount(1, $credentials);
        $credential = $credentials[0];
        self::assertIsArray($credential);
        self::assertIsString($credential['type']);
        self::assertIsString($credential['credentialData']);
        self::assertIsString($credential['secretData']);

        return [
            'type' => $credential['type'],
            'credentialData' => $credential['credentialData'],
            'secretData' => $credential['secretData'],
        ];
    }
}
