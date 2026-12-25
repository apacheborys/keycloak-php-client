<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Tests\E2E;

use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\AttributeDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\UserProfileDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\AttributeValidatorsDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\AttributeValidatorType;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\LengthValidatorDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\PatternValidatorDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\UpUsernameNotIdnHomographValidatorDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\DeleteUserProfileAttributeDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\EnsureUserIdentifierAttributeDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\GetUserProfileDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\UpdateUserProfileAttributeDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\AttributeValueDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\CreateUserDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\CreateUserProfileDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\DeleteUserDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\SearchUsersDto;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakNotFoundException;
use Apacheborys\KeycloakPhpClient\Http\KeycloakHttpClientInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakServiceInterface;
use Apacheborys\KeycloakPhpClient\Tests\E2E\Support\E2ETestCase;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\Group;
use Ramsey\Uuid\UuidInterface;

/**
 * Covers user-profile attribute validators against a real Keycloak.
 *
 * Two things can only be proven here, not against a mock:
 *
 * 1. Keycloak accepts the configuration this library writes, and returns it unchanged, for every
 *    validator type the DTOs model - including the exact scalar representation.
 * 2. A validator declared through the library is actually enforced by the server when a user is
 *    saved, so "the attribute has a pattern validator" is a real constraint and not just a document.
 *
 * It also guards the read-modify-write contract that matters most in practice: validators somebody
 * configured in the Admin Console (here: written directly, as the console would) survive a later
 * ensureUserIdentifierAttribute() call, and the realm's own attributes are not rewritten.
 *
 * Everything is created with a per-run name and removed in tearDownAfterClass().
 */
#[Group('e2e')]
final class UserProfileValidatorsE2ETest extends E2ETestCase
{
    private static KeycloakHttpClientInterface $httpClient;
    private static KeycloakServiceInterface $service;
    private static string $attributeName;
    private static ?UuidInterface $createdUserId = null;

    /** @var array<string, array<string, array<string, mixed>>> */
    private static array $realmValidatorsBefore = [];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::$httpClient = self::createHttpClient();
        self::$service = self::createService(httpClient: self::$httpClient, mappers: []);
        self::$attributeName = self::resourceName('validated-id');
        self::$realmValidatorsBefore = self::validatorsOfRealmOwnedAttributes(self::profile());
    }

    public static function tearDownAfterClass(): void
    {
        if (!isset(self::$httpClient)) {
            return; // skipped: nothing was created
        }

        $realm = self::$config->realm;

        if (self::$createdUserId !== null) {
            self::cleanup(static function () use ($realm): void {
                try {
                    self::$httpClient->deleteUser(
                        new DeleteUserDto(realm: $realm, userId: self::$createdUserId),
                    );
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

    public function testAttributeIsCreatedWithTheDeclaredValidators(): void
    {
        self::ensure(
            new AttributeValidatorsDto([
                new LengthValidatorDto(min: 3, max: 36),
                new PatternValidatorDto(pattern: '^[a-z0-9-]+$', errorMessage: 'invalid-external-id'),
            ]),
        );

        $attribute = self::requireAttribute();

        $length = $attribute->getValidator(AttributeValidatorType::LENGTH);
        self::assertInstanceOf(LengthValidatorDto::class, $length);
        self::assertSame(3, $length->getMin());
        self::assertSame(36, $length->getMax());

        $pattern = $attribute->getValidator(AttributeValidatorType::PATTERN);
        self::assertInstanceOf(PatternValidatorDto::class, $pattern);
        self::assertSame('^[a-z0-9-]+$', $pattern->getPattern());
        self::assertSame('invalid-external-id', $pattern->getErrorMessage());

        // Keycloak stores the configuration exactly as it was sent.
        self::assertSame(
            [
                'length' => ['min' => 3, 'max' => 36],
                'pattern' => ['pattern' => '^[a-z0-9-]+$', 'error-message' => 'invalid-external-id'],
            ],
            $attribute->getValidations(),
        );
    }

    #[Depends('testAttributeIsCreatedWithTheDeclaredValidators')]
    public function testKeycloakRejectsAValueViolatingADeclaredValidator(): void
    {
        $exception = null;

        try {
            self::createUser(suffix: 'invalid', identifier: 'NOT VALID');
        } catch (KeycloakException $caught) {
            $exception = $caught;
        }

        self::assertNotNull($exception, 'Keycloak accepted a value the pattern validator forbids.');
        self::assertSame(400, $exception->getContext()->getStatusCode());
        self::assertStringContainsString(
            'invalid-external-id',
            (string) $exception->getContext()->getResponseBody(),
        );
    }

    #[Depends('testKeycloakRejectsAValueViolatingADeclaredValidator')]
    public function testKeycloakAcceptsAValueSatisfyingTheDeclaredValidators(): void
    {
        self::createUser(suffix: 'valid', identifier: 'valid-external-id');

        $matches = self::$httpClient->getUsers(
            new SearchUsersDto(
                realm: self::$config->realm,
                username: self::resourceName('valid'),
                exact: true,
            ),
        );

        self::assertCount(1, $matches);
        self::$createdUserId = $matches[0]->getId();
    }

    /**
     * The attribute is shared: the realm may add validators the application never declared.
     * Those must survive the next ensureUserIdentifierAttribute() call.
     */
    #[Depends('testAttributeIsCreatedWithTheDeclaredValidators')]
    public function testValidatorsConfiguredInKeycloakSurviveTheNextEnsureCall(): void
    {
        // What an administrator would do in the Admin Console, outside of this library's declaration.
        self::$httpClient->updateUserProfileAttribute(
            new UpdateUserProfileAttributeDto(
                realm: self::$config->realm,
                attribute: self::requireAttribute()->withValidator(new UpUsernameNotIdnHomographValidatorDto()),
            ),
        );

        self::ensure(new AttributeValidatorsDto([new LengthValidatorDto(min: 3, max: 36)]));

        $attribute = self::requireAttribute();
        self::assertInstanceOf(
            UpUsernameNotIdnHomographValidatorDto::class,
            $attribute->getValidator(AttributeValidatorType::UP_USERNAME_NOT_IDN_HOMOGRAPH),
        );
        self::assertTrue($attribute->hasValidator(AttributeValidatorType::PATTERN));
        self::assertSame(
            ['length', 'pattern', 'up-username-not-idn-homograph'],
            array_keys($attribute->getValidations()),
        );
    }

    #[Depends('testValidatorsConfiguredInKeycloakSurviveTheNextEnsureCall')]
    public function testDeclaringAValidatorOfAnExistingTypeReplacesOnlyThatType(): void
    {
        self::ensure(new AttributeValidatorsDto([new LengthValidatorDto(min: 5, max: 50)]));

        $attribute = self::requireAttribute();
        self::assertSame(
            [
                'length' => ['min' => 5, 'max' => 50],
                'pattern' => ['pattern' => '^[a-z0-9-]+$', 'error-message' => 'invalid-external-id'],
                'up-username-not-idn-homograph' => [],
            ],
            $attribute->getValidations(),
        );
    }

    #[Depends('testDeclaringAValidatorOfAnExistingTypeReplacesOnlyThatType')]
    public function testRepeatingTheSameDeclarationLeavesTheDocumentUnchanged(): void
    {
        $before = self::profile()->toKeycloakJson();

        self::ensure(new AttributeValidatorsDto([new LengthValidatorDto(min: 5, max: 50)]));

        self::assertSame($before, self::profile()->toKeycloakJson());
    }

    /**
     * Keycloak saves the user profile as one document, so every write of our attribute rewrites the
     * realm's own attributes too. Their validators (username length, email, prohibited characters,
     * ...) must come back exactly as they were before this test class touched anything.
     */
    #[Depends('testRepeatingTheSameDeclarationLeavesTheDocumentUnchanged')]
    public function testValidatorsOfRealmOwnedAttributesAreNotRewritten(): void
    {
        self::assertNotSame([], self::$realmValidatorsBefore, 'The realm has no attributes to protect.');
        self::assertSame(
            self::$realmValidatorsBefore,
            self::validatorsOfRealmOwnedAttributes(self::profile()),
        );
    }

    private static function ensure(AttributeValidatorsDto $validators): void
    {
        self::$service->ensureUserIdentifierAttribute(
            realm: self::$config->realm,
            dto: new EnsureUserIdentifierAttributeDto(
                attributeName: self::$attributeName,
                displayName: 'E2E validated id ' . self::$runId,
                createIfMissing: true,
                exposeInJwt: false,
                validators: $validators,
            ),
        );
    }

    private static function createUser(string $suffix, string $identifier): void
    {
        self::$httpClient->createUser(
            new CreateUserDto(
                profile: new CreateUserProfileDto(
                    username: self::resourceName($suffix),
                    email: self::resourceName($suffix) . '@example.test',
                    emailVerified: true,
                    enabled: true,
                    firstName: 'Validator',
                    lastName: 'Probe',
                    realm: self::$config->realm,
                    attributes: [
                        new AttributeValueDto(
                            attributeName: self::$attributeName,
                            attributeValue: [$identifier],
                        ),
                        // The realm may already require application attributes of its own.
                        ...self::requiredRealmAttributeValues(
                            httpClient: self::$httpClient,
                            managedAttributeNames: [self::$attributeName],
                        ),
                    ],
                ),
            ),
        );
    }

    private static function profile(): UserProfileDto
    {
        return self::$httpClient->getUserProfile(new GetUserProfileDto(realm: self::$config->realm));
    }

    private static function requireAttribute(): AttributeDto
    {
        $attribute = self::profile()->getAttribute(self::$attributeName);
        self::assertNotNull($attribute, sprintf('Attribute "%s" is missing.', self::$attributeName));

        return $attribute;
    }

    /**
     * @return array<string, array<string, array<string, mixed>>>
     */
    private static function validatorsOfRealmOwnedAttributes(UserProfileDto $profile): array
    {
        $validators = [];
        foreach ($profile->getAttributes() as $attribute) {
            if ($attribute->getName() === self::$attributeName) {
                continue;
            }

            $validators[$attribute->getName()] = $attribute->getValidations();
        }

        return $validators;
    }
}
