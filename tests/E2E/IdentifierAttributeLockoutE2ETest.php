<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Tests\E2E;

use Apacheborys\KeycloakPhpClient\DTO\PasswordDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\AttributeDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\AttributeRequiredDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\UserProfileDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\DeleteUserProfileAttributeDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\EnsureUserIdentifierAttributeDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\GetUserProfileDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\UpdateUserProfileAttributeDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\DeleteUserDto;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakNotFoundException;
use Apacheborys\KeycloakPhpClient\Http\KeycloakHttpClientFactory;
use Apacheborys\KeycloakPhpClient\Http\KeycloakHttpClientInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakServiceInterface;
use Apacheborys\KeycloakPhpClient\Tests\E2E\Support\E2ETestCase;
use Apacheborys\KeycloakPhpClient\Tests\E2E\Support\E2EUserMapper;
use Apacheborys\KeycloakPhpClient\Tests\Service\Fixtures\ServiceTestUser;
use Apacheborys\KeycloakPhpClient\Tests\Support\Cache\InMemoryCachePool;
use Apacheborys\KeycloakPhpClient\Tests\Support\Http\NativePsr18Client;
use Apacheborys\KeycloakPhpClient\Tests\Support\Http\SimpleRequestFactory;
use Apacheborys\KeycloakPhpClient\Tests\Support\Http\SimpleStreamFactory;
use Apacheborys\KeycloakPhpClient\ValueObject\AttributeRequirement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\Group;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Ramsey\Uuid\UuidInterface;
use Throwable;

/**
 * Keycloak blocks the login of a user who has no value for a required user-profile attribute
 * ("Account is not fully set up"). Applications add the identifier attribute to realms that already
 * have users, so creating it must not lock them out, and a realm that an older release made required
 * must heal once the application declares the attribute optional. Asked of a real Keycloak, because
 * the lock-out is Keycloak's behavior, not the library's (ADR 0006).
 */
#[Group('e2e')]
final class IdentifierAttributeLockoutE2ETest extends E2ETestCase
{
    private static KeycloakHttpClientInterface $httpClient;
    private static KeycloakServiceInterface $service;
    /** PUTs of the realm's user profile, i.e. writes ensure made. */
    private static int $profileWrites = 0;
    private static string $attributeName;
    private static string $password;
    private static ?UuidInterface $userId = null;
    private static string $firstName = 'Carol';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::$attributeName = self::resourceName('lockout-id');
        self::$password = 'E2e-' . self::$runId . '-Pa55word!';
        self::$httpClient = new KeycloakHttpClientFactory()->create(
            config: self::$config->toClientConfig(),
            httpClient: self::countingProfileWrites(new NativePsr18Client()),
            requestFactory: new SimpleRequestFactory(),
            streamFactory: new SimpleStreamFactory(),
            cache: new InMemoryCachePool(),
        );
        self::$service = self::createService(
            httpClient: self::$httpClient,
            mappers: [
                // The user is created before the identifier attribute exists and gets no value for
                // it: the local id goes to an attribute nobody declares, like users that predate
                // the migration.
                new E2EUserMapper(
                    config: self::$config,
                    localUserIdAttributeName: self::resourceName('undeclared'),
                    requiredRealmAttributes: self::requiredRealmAttributeValues(
                        httpClient: self::$httpClient,
                        managedAttributeNames: [],
                    ),
                ),
            ],
        );
    }

    public static function tearDownAfterClass(): void
    {
        if (!isset(self::$httpClient)) {
            return; // skipped: nothing was created
        }

        $realm = self::$config->realm;
        $userId = self::$userId;
        if ($userId !== null) {
            self::cleanup(static function () use ($realm, $userId): void {
                try {
                    self::$httpClient->deleteUser(new DeleteUserDto(realm: $realm, userId: $userId));
                } catch (KeycloakNotFoundException) {
                    // already gone
                }
            });
        }

        self::cleanup(static function () use ($realm): void {
            if (self::profile()->hasAttribute(self::$attributeName)) {
                self::$httpClient->deleteUserProfileAttribute(
                    new DeleteUserProfileAttributeDto(realm: $realm, attributeName: self::$attributeName),
                );
            }
        });
    }

    public function testCreatingTheAttributeLeavesAUserWithoutAValueUsable(): void
    {
        self::$userId = self::$service
            ->createUser(self::localUser(), new PasswordDto(plainPassword: self::$password))
            ->getId();
        self::assertTrue(self::canLogIn(), 'Precondition: the user logs in before the attribute exists.');

        self::$service->ensureUserIdentifierAttribute(realm: self::$config->realm, dto: self::ensureDto(null));

        self::assertTrue(self::canLogIn(), 'FF-3: the user without a value still logs in');
        self::assertTrue(self::administratorCanUpdateTheUser(), 'FF-3: the application can still sync the user');
        self::assertNull(self::attribute()->getRequired(), 'an undeclared requirement creates it optional');
    }

    #[Depends('testCreatingTheAttributeLeavesAUserWithoutAValueUsable')]
    public function testDeclaringItOptionalHealsARealmThatAnOlderReleaseMadeRequired(): void
    {
        // The rule older releases wrote. Keycloak 26 then rejects every admin create or update of a
        // user without a value ("error-user-attribute-required"); with "user" also allowed to edit
        // the attribute (releases before 0.1.1) it blocks the user's login as well.
        self::$httpClient->updateUserProfileAttribute(new UpdateUserProfileAttributeDto(
            realm: self::$config->realm,
            attribute: self::attribute()->withRequired(new AttributeRequiredDto(roles: ['admin', 'user'])),
        ));
        self::assertFalse(
            self::administratorCanUpdateTheUser(),
            'Precondition: Keycloak rejects updating a user who lacks a required value.',
        );

        self::$service->ensureUserIdentifierAttribute(
            realm: self::$config->realm,
            dto: self::ensureDto(AttributeRequirement::optional()),
        );

        self::assertNull(self::attribute()->getRequired(), 'optional() removes the rule in Keycloak');
        self::assertTrue(self::administratorCanUpdateTheUser(), 'the application can sync the user again');
        self::assertTrue(self::canLogIn());
    }

    /**
     * @return iterable<string, array{AttributeRequirement, array<string, mixed>|null}>
     */
    public static function declarations(): iterable
    {
        yield 'required for admin' => [
            AttributeRequirement::required(new AttributeRequiredDto(roles: ['admin'])),
            ['roles' => ['admin']],
        ];
        yield 'always required' => [AttributeRequirement::required(new AttributeRequiredDto()), []];
        yield 'optional' => [AttributeRequirement::optional(), null];
    }

    /**
     * @param array<string, mixed>|null $expectedRule
     */
    #[Depends('testDeclaringItOptionalHealsARealmThatAnOlderReleaseMadeRequired')]
    #[DataProvider('declarations')]
    public function testASecondEnsureWritesNothing(AttributeRequirement $declared, ?array $expectedRule): void
    {
        self::$service->ensureUserIdentifierAttribute(realm: self::$config->realm, dto: self::ensureDto($declared));
        self::assertSame($expectedRule, self::attribute()->getRequired()?->toArray());

        $writes = self::$profileWrites;
        self::$service->ensureUserIdentifierAttribute(realm: self::$config->realm, dto: self::ensureDto($declared));

        self::assertSame(
            $writes,
            self::$profileWrites,
            'FF-2 against Keycloak: what Keycloak stores compares equal to the declaration',
        );
    }

    private static function ensureDto(?AttributeRequirement $requirement): EnsureUserIdentifierAttributeDto
    {
        return new EnsureUserIdentifierAttributeDto(
            attributeName: self::$attributeName,
            displayName: 'E2E lockout id ' . self::$runId,
            createIfMissing: true,
            requirement: $requirement,
        );
    }

    /**
     * What the application's user sync does: an admin API update of a user, here a change of the
     * first name, without a value for the identifier attribute.
     */
    private static function administratorCanUpdateTheUser(): bool
    {
        $current = self::localUser();
        try {
            self::$service->updateUser($current, self::localUser(firstName: $current->getFirstName() . 'x'));
            self::$firstName .= 'x';

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    private static function canLogIn(): bool
    {
        try {
            self::$service->loginUser(self::localUser(), self::$password);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    private static function profile(): UserProfileDto
    {
        return self::$httpClient->getUserProfile(new GetUserProfileDto(realm: self::$config->realm));
    }

    private static function attribute(): AttributeDto
    {
        return self::profile()->getAttribute(self::$attributeName)
            ?? throw new \LogicException('Identifier attribute is missing.');
    }

    private static function localUser(?string $firstName = null): ServiceTestUser
    {
        return new ServiceTestUser(
            keycloakId: self::$userId?->toString(),
            username: self::resourceName('carol'),
            email: self::resourceName('carol') . '@example.test',
            emailVerified: true,
            firstName: $firstName ?? self::$firstName,
            lastName: 'E2E',
            enabled: true,
            roles: [],
            id: 'local-' . self::$runId,
        );
    }

    private static function countingProfileWrites(ClientInterface $inner): ClientInterface
    {
        return new readonly class ($inner) implements ClientInterface {
            public function __construct(private ClientInterface $inner)
            {
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                if ($request->getMethod() === 'PUT' && str_ends_with($request->getUri()->getPath(), '/users/profile')) {
                    IdentifierAttributeLockoutE2ETest::recordProfileWrite();
                }

                return $this->inner->sendRequest($request);
            }
        };
    }

    /**
     * @internal called by the counting HTTP client only
     */
    public static function recordProfileWrite(): void
    {
        ++self::$profileWrites;
    }
}
