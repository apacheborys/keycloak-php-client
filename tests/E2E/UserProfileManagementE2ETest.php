<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Tests\E2E;

use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Annotations\AttributeAnnotation;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Annotations\AttributeAnnotationsDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Annotations\InputType;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\AttributeDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\AttributeRequiredDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\AttributeSelectorDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\UserProfileDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\UserProfileGroupDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\AttributeValidatorType;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\AttributeValidatorsDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\LengthValidatorDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\OptionsValidatorDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\CreateUserProfileAttributeDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\CreateUserProfileGroupDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\DeleteUserProfileAttributeDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\DeleteUserProfileGroupDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\GetUserProfileDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\UpdateUserProfileAttributeDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\UpdateUserProfileGroupDto;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakException;
use Assert\AssertionFailedException;
use Apacheborys\KeycloakPhpClient\Http\UserProfileManagementHttpClientInterface;
use Apacheborys\KeycloakPhpClient\Tests\E2E\Support\E2ETestCase;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;

/**
 * Drives Realm Settings -> User profile through the specialized HTTP client alone, as an application
 * that does not use the service layer would: the client is held as
 * UserProfileManagementHttpClientInterface, so nothing here can rely on the facade or on
 * KeycloakUserIdentifierAttributeService.
 *
 * It covers both tabs of that screen - **Attributes** and **Attribute groups** - and every field the
 * console offers for an attribute: display name, group, "Enabled when" (selector), "Required for" and
 * "Required when" (required roles and scopes), permissions, multivalued, annotations and validators.
 *
 * The group and the attribute are removed in tearDownAfterClass().
 */
#[Group('e2e')]
final class UserProfileManagementE2ETest extends E2ETestCase
{
    /** A client scope every realm has, so "Enabled when" and "Required when" can be exercised. */
    private const string SCOPE = 'profile';

    private static UserProfileManagementHttpClientInterface $client;
    private static string $attributeName;
    private static string $groupName;

    /** @var array<string, array<string, mixed>> */
    private static array $realmAttributesBefore = [];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::$client = self::createHttpClient();
        self::$attributeName = self::resourceName('profile-attr');
        self::$groupName = self::resourceName('group');
        self::$realmAttributesBefore = self::realmOwnedAttributes(self::profile());
    }

    public static function tearDownAfterClass(): void
    {
        if (!isset(self::$client)) {
            return; // skipped: nothing was created
        }

        $realm = self::$config->realm;

        self::cleanup(static function () use ($realm): void {
            if (self::profile()->hasAttribute(self::$attributeName)) {
                self::$client->deleteUserProfileAttribute(
                    new DeleteUserProfileAttributeDto(realm: $realm, attributeName: self::$attributeName),
                );
            }
        });

        self::cleanup(static function () use ($realm): void {
            if (self::profile()->hasGroup(self::$groupName)) {
                self::$client->deleteUserProfileGroup(
                    new DeleteUserProfileGroupDto(realm: $realm, groupName: self::$groupName),
                );
            }
        });
    }

    public function testUserProfileIsReadThroughTheSpecializedClient(): void
    {
        $profile = self::profile();

        // Every realm ships these; reading must not depend on anything the suite created.
        self::assertTrue($profile->hasAttribute('username'));
        self::assertTrue($profile->hasAttribute('email'));
        self::assertFalse($profile->hasAttribute(self::$attributeName));
    }

    #[Depends('testUserProfileIsReadThroughTheSpecializedClient')]
    public function testAttributeGroupIsCreated(): void
    {
        $profile = self::$client->createUserProfileGroup(
            new CreateUserProfileGroupDto(
                realm: self::$config->realm,
                group: new UserProfileGroupDto(
                    name: self::$groupName,
                    displayHeader: 'E2E group ' . self::$runId,
                    displayDescription: 'Created through the user-profile client',
                    annotations: ['collapsed' => 'true'],
                ),
            ),
        );

        // The call returns the resulting document, so no second read is needed.
        self::assertTrue($profile->hasGroup(self::$groupName));

        $group = self::profile()->getGroup(self::$groupName);
        self::assertNotNull($group);
        self::assertSame('E2E group ' . self::$runId, $group->getDisplayHeader());
        self::assertSame('Created through the user-profile client', $group->getDisplayDescription());
        self::assertSame(['collapsed' => 'true'], $group->getAnnotations());
    }

    #[Depends('testAttributeGroupIsCreated')]
    public function testAttributeIsCreatedWithEveryFieldTheConsoleOffers(): void
    {
        self::$client->createUserProfileAttribute(
            new CreateUserProfileAttributeDto(
                realm: self::$config->realm,
                attribute: new AttributeDto(
                    name: self::$attributeName,
                    displayName: 'E2E profile attribute',
                    permissions: ['view' => ['admin', 'user'], 'edit' => ['admin']],
                    multivalued: false,
                    annotations: [
                        AttributeAnnotation::INPUT_TYPE->value => InputType::SELECT->value,
                        // Annotation values are not only strings: Keycloak stores objects too.
                        AttributeAnnotation::INPUT_OPTION_LABELS->value => ['alpha' => 'Alpha', 'beta' => 'Beta'],
                        AttributeAnnotation::INPUT_HELPER_TEXT_BEFORE->value => 'Pick one',
                        AttributeAnnotation::INPUT_HELPER_TEXT_AFTER->value => 'Only alpha or beta',
                        AttributeAnnotation::INPUT_TYPE_PLACEHOLDER->value => 'Choose a value',
                        AttributeAnnotation::INPUT_TYPE_SIZE->value => 2,
                        // Keycloak does not police annotation keys, and neither does the library.
                        'acme-custom-annotation' => 'kept',
                    ],
                    required: new AttributeRequiredDto(roles: ['admin'], scopes: [self::SCOPE]),
                    validators: new AttributeValidatorsDto([
                        new OptionsValidatorDto(options: ['alpha', 'beta']),
                    ]),
                    group: self::$groupName,
                    selector: new AttributeSelectorDto(scopes: [self::SCOPE]),
                ),
            ),
        );

        $attribute = self::requireAttribute();

        self::assertSame('E2E profile attribute', $attribute->getDisplayName());
        self::assertSame(['view' => ['admin', 'user'], 'edit' => ['admin']], $attribute->getPermissions());
        self::assertFalse($attribute->isMultivalued());

        // Attribute group.
        self::assertSame(self::$groupName, $attribute->getGroup());
        self::assertSame(
            [self::$attributeName],
            array_map(
                static fn (AttributeDto $item): string => $item->getName(),
                self::profile()->getAttributesOfGroup(self::$groupName),
            ),
        );

        // "Enabled when".
        self::assertSame([self::SCOPE], $attribute->getSelector()?->getScopes());
        self::assertFalse($attribute->isAlwaysEnabled());

        // "Required for" and "Required when".
        self::assertSame(['admin'], $attribute->getRequired()?->getRoles());
        self::assertSame([self::SCOPE], $attribute->getRequired()?->getScopes());
        self::assertFalse($attribute->getRequired()?->isAlways());

        // Annotations: typed reads of what Keycloak stored, including a non-string value.
        $annotations = $attribute->getAnnotations();
        self::assertSame(InputType::SELECT, $annotations->getInputType());
        self::assertTrue($annotations->getInputType()?->hasOptions());
        self::assertSame(['alpha' => 'Alpha', 'beta' => 'Beta'], $annotations->getOptionLabels());
        self::assertSame('Pick one', $annotations->getHelperTextBefore());
        self::assertSame('Only alpha or beta', $annotations->getHelperTextAfter());
        self::assertSame('Choose a value', $annotations->getPlaceholder());
        self::assertSame(2, $annotations->getSize());
        self::assertSame(['acme-custom-annotation' => 'kept'], $annotations->getExtra());
        self::assertFalse($annotations->has(AttributeAnnotation::INPUT_TYPE_PATTERN));
        self::assertNull($annotations->getPattern());

        // Validators.
        $options = $attribute->getValidator(AttributeValidatorType::OPTIONS);
        self::assertInstanceOf(OptionsValidatorDto::class, $options);
        self::assertSame(['alpha', 'beta'], $options->getOptions());
    }

    #[Depends('testAttributeIsCreatedWithEveryFieldTheConsoleOffers')]
    public function testAttributeIsUpdatedWithoutLosingTheFieldsNotSent(): void
    {
        self::$client->updateUserProfileAttribute(
            new UpdateUserProfileAttributeDto(
                realm: self::$config->realm,
                attribute: self::requireAttribute()
                    ->withSelector(new AttributeSelectorDto())
                    ->withValidator(new LengthValidatorDto(min: 4, max: 5)),
            ),
        );

        $attribute = self::requireAttribute();

        self::assertTrue($attribute->isAlwaysEnabled());
        self::assertSame(4, $attribute->getValidator(AttributeValidatorType::LENGTH)?->getConfig()['min'] ?? null);
        // Untouched fields survived the document rewrite.
        self::assertSame(self::$groupName, $attribute->getGroup());
        self::assertSame('E2E profile attribute', $attribute->getDisplayName());
        self::assertSame(['admin'], $attribute->getRequired()?->getRoles());
        self::assertTrue($attribute->hasValidator(AttributeValidatorType::OPTIONS));
        self::assertSame(InputType::SELECT, $attribute->getAnnotations()->getInputType());
        self::assertSame(['alpha' => 'Alpha', 'beta' => 'Beta'], $attribute->getAnnotations()->getOptionLabels());
    }

    /**
     * Annotations are edited one row at a time in the console, and their values are not all strings.
     * Keycloak must give back exactly what was written, including the representation.
     */
    #[Depends('testAttributeIsCreatedWithEveryFieldTheConsoleOffers')]
    public function testAnnotationsAreChangedIndividuallyAndKeptVerbatim(): void
    {
        self::$client->updateUserProfileAttribute(
            new UpdateUserProfileAttributeDto(
                realm: self::$config->realm,
                attribute: self::requireAttribute()
                    ->withAnnotation(AttributeAnnotation::INPUT_HELPER_TEXT_BEFORE, 'Pick exactly one')
                    ->withAnnotation(AttributeAnnotation::INPUT_OPTION_LABELS_I18N_PREFIX, 'profile.option')
                    ->withoutAnnotation(AttributeAnnotation::INPUT_TYPE_PLACEHOLDER),
            ),
        );

        $annotations = self::requireAttribute()->getAnnotations();

        self::assertSame('Pick exactly one', $annotations->getHelperTextBefore());
        self::assertSame('profile.option', $annotations->getOptionLabelsI18nPrefix());
        self::assertFalse($annotations->has(AttributeAnnotation::INPUT_TYPE_PLACEHOLDER));
        self::assertNull($annotations->getPlaceholder());

        // Everything not addressed is still there, with the value that was written.
        self::assertSame(InputType::SELECT, $annotations->getInputType());
        self::assertSame('Only alpha or beta', $annotations->getHelperTextAfter());
        self::assertSame(['alpha' => 'Alpha', 'beta' => 'Beta'], $annotations->getOptionLabels());
        self::assertSame(['acme-custom-annotation' => 'kept'], $annotations->getExtra());
        self::assertSame(2, $annotations->getSize());
        self::assertSame(2, $annotations->toKeycloakArray()[AttributeAnnotation::INPUT_TYPE_SIZE->value]);
    }

    /**
     * Numeric annotations written as strings - which is what the Admin Console sends - must come
     * back as strings, and still read as numbers.
     */
    #[Depends('testAnnotationsAreChangedIndividuallyAndKeptVerbatim')]
    public function testAnnotationWrittenAsAStringIsNotRewrittenAsANumber(): void
    {
        self::$client->updateUserProfileAttribute(
            new UpdateUserProfileAttributeDto(
                realm: self::$config->realm,
                attribute: self::requireAttribute()->withAnnotation(AttributeAnnotation::INPUT_TYPE_SIZE, '3'),
            ),
        );

        $annotations = self::requireAttribute()->getAnnotations();

        self::assertSame('3', $annotations->toKeycloakArray()[AttributeAnnotation::INPUT_TYPE_SIZE->value]);
        self::assertSame(3, $annotations->getSize());
    }

    /**
     * An input type Keycloak would silently ignore is refused in the application; a value this
     * library does not model yet can still be written through the lenient entry point.
     */
    #[Depends('testAnnotationWrittenAsAStringIsNotRewrittenAsANumber')]
    public function testAnUnknownInputTypeIsRefusedWhenDeclaredAndAcceptedWhenForced(): void
    {
        $attribute = self::requireAttribute();

        try {
            $attribute->withAnnotation(AttributeAnnotation::INPUT_TYPE, 'selectt');
            self::fail('A misspelled input type was accepted.');
        } catch (AssertionFailedException $exception) {
            self::assertStringContainsString('inputType', $exception->getMessage());
        }

        self::$client->updateUserProfileAttribute(
            new UpdateUserProfileAttributeDto(
                realm: self::$config->realm,
                attribute: $attribute->withAnnotations(
                    AttributeAnnotationsDto::fromKeycloakArray(
                        array_replace($attribute->getAnnotations()->toKeycloakArray(), ['inputType' => 'html5-week']),
                    ),
                ),
            ),
        );

        $annotations = self::requireAttribute()->getAnnotations();
        self::assertSame('html5-week', $annotations->getInputTypeValue());
        self::assertNull($annotations->getInputType(), 'An unmodelled input type must not be guessed.');

        // Put the attribute back into a state the rest of the class expects.
        self::$client->updateUserProfileAttribute(
            new UpdateUserProfileAttributeDto(
                realm: self::$config->realm,
                attribute: self::requireAttribute()
                    ->withAnnotation(AttributeAnnotation::INPUT_TYPE, InputType::SELECT),
            ),
        );
        self::assertSame(InputType::SELECT, self::requireAttribute()->getAnnotations()->getInputType());
    }

    /**
     * Removal has to reach Keycloak: the update rewrites the whole document, so a validator dropped
     * locally must not be restored from the copy that was read first.
     */
    #[Depends('testAttributeIsUpdatedWithoutLosingTheFieldsNotSent')]
    public function testValidatorIsRemovedFromTheAttribute(): void
    {
        self::assertTrue(self::requireAttribute()->hasValidator(AttributeValidatorType::LENGTH));

        self::$client->updateUserProfileAttribute(
            new UpdateUserProfileAttributeDto(
                realm: self::$config->realm,
                attribute: self::requireAttribute()->withoutValidator(AttributeValidatorType::LENGTH),
            ),
        );

        $attribute = self::requireAttribute();
        self::assertFalse($attribute->hasValidator(AttributeValidatorType::LENGTH));
        // The validator that was not addressed is still there.
        self::assertTrue($attribute->hasValidator(AttributeValidatorType::OPTIONS));
    }

    #[Depends('testAttributeGroupIsCreated')]
    public function testAttributeGroupIsUpdated(): void
    {
        self::$client->updateUserProfileGroup(
            new UpdateUserProfileGroupDto(
                realm: self::$config->realm,
                group: new UserProfileGroupDto(
                    name: self::$groupName,
                    displayHeader: 'E2E group renamed',
                    displayDescription: 'Updated through the user-profile client',
                ),
            ),
        );

        $group = self::profile()->getGroup(self::$groupName);
        self::assertSame('E2E group renamed', $group?->getDisplayHeader());
        self::assertSame('Updated through the user-profile client', $group?->getDisplayDescription());
    }

    /**
     * Keycloak validates the document as a whole, so an attribute may not be left pointing at a
     * group that is gone. The client surfaces that as a typed Keycloak exception.
     */
    #[Depends('testAttributeIsCreatedWithEveryFieldTheConsoleOffers')]
    public function testGroupCannotBeDeletedWhileAnAttributeStillReferencesIt(): void
    {
        $exception = null;

        try {
            self::$client->deleteUserProfileGroup(
                new DeleteUserProfileGroupDto(realm: self::$config->realm, groupName: self::$groupName),
            );
        } catch (KeycloakException $caught) {
            $exception = $caught;
        }

        self::assertNotNull($exception, 'Keycloak accepted a group deletion that orphans an attribute.');
        self::assertSame(400, $exception->getContext()->getStatusCode());
        self::assertStringContainsString(self::$groupName, (string) $exception->getContext()->getResponseBody());
        self::assertTrue(self::profile()->hasGroup(self::$groupName));
    }

    #[Depends('testGroupCannotBeDeletedWhileAnAttributeStillReferencesIt')]
    public function testGroupIsDeletedOnceTheAttributeLeavesIt(): void
    {
        self::$client->updateUserProfileAttribute(
            new UpdateUserProfileAttributeDto(
                realm: self::$config->realm,
                attribute: self::requireAttribute()->withGroup(null),
            ),
        );
        self::assertNull(self::requireAttribute()->getGroup());

        $profile = self::$client->deleteUserProfileGroup(
            new DeleteUserProfileGroupDto(realm: self::$config->realm, groupName: self::$groupName),
        );

        self::assertFalse($profile->hasGroup(self::$groupName));
        self::assertFalse(self::profile()->hasGroup(self::$groupName));
        self::assertTrue(self::profile()->hasAttribute(self::$attributeName));
    }

    #[Depends('testGroupIsDeletedOnceTheAttributeLeavesIt')]
    public function testCreatingSomethingThatExistsIsRejectedBeforeTheRequestIsSent(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains(self::$attributeName);

        self::$client->createUserProfileAttribute(
            new CreateUserProfileAttributeDto(
                realm: self::$config->realm,
                attribute: new AttributeDto(name: self::$attributeName),
            ),
        );
    }

    #[Depends('testGroupIsDeletedOnceTheAttributeLeavesIt')]
    public function testDeletingSomethingAbsentIsRejectedBeforeTheRequestIsSent(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains(self::$groupName);

        self::$client->deleteUserProfileGroup(
            new DeleteUserProfileGroupDto(realm: self::$config->realm, groupName: self::$groupName),
        );
    }

    #[Depends('testCreatingSomethingThatExistsIsRejectedBeforeTheRequestIsSent')]
    public function testAttributeIsDeleted(): void
    {
        $profile = self::$client->deleteUserProfileAttribute(
            new DeleteUserProfileAttributeDto(
                realm: self::$config->realm,
                attributeName: self::$attributeName,
            ),
        );

        self::assertFalse($profile->hasAttribute(self::$attributeName));
        self::assertFalse(self::profile()->hasAttribute(self::$attributeName));
    }

    /**
     * Every write above rewrote the whole document; the realm's own attributes must come out of it
     * exactly as they went in.
     */
    #[Depends('testAttributeIsDeleted')]
    public function testRealmOwnedAttributesAreUnchanged(): void
    {
        self::assertNotSame([], self::$realmAttributesBefore);
        self::assertSame(self::$realmAttributesBefore, self::realmOwnedAttributes(self::profile()));
    }

    private static function profile(): UserProfileDto
    {
        return self::$client->getUserProfile(new GetUserProfileDto(realm: self::$config->realm));
    }

    private static function requireAttribute(): AttributeDto
    {
        $attribute = self::profile()->getAttribute(self::$attributeName);
        self::assertNotNull($attribute, sprintf('Attribute "%s" is missing.', self::$attributeName));

        return $attribute;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function realmOwnedAttributes(UserProfileDto $profile): array
    {
        $attributes = [];
        foreach ($profile->getAttributes() as $attribute) {
            if ($attribute->getName() === self::$attributeName) {
                continue;
            }

            $attributes[$attribute->getName()] = $attribute->toArray();
        }

        return $attributes;
    }
}
