<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Tests\DTO\Realm\UserProfile;

use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Annotations\AttributeAnnotation;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Annotations\InputType;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\AttributeDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\AttributeRequiredDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\AttributeSelectorDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\AttributeValidatorsDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\AttributeValidatorType;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\LengthValidatorDto;
use Assert\AssertionFailedException;
use Assert\InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class AttributeDtoTest extends TestCase
{
    public function testFromArrayAndToArray(): void
    {
        $dto = AttributeDto::fromArray(
            [
                'group' => 'user-metadata',
                'required' => [
                    'roles' => ['admin'],
                ],
                'selector' => [
                    'scopes' => ['openid'],
                ],
                'defaultValue' => 'generated',
                'name' => 'external-user-id',
                'displayName' => 'External user id',
                'validations' => [
                    'length' => [
                        'min' => '3',
                        'max' => '255',
                    ],
                    'custom-validator' => [
                        'enabled' => true,
                    ],
                ],
                'permissions' => [
                    'view' => ['admin', 'manager'],
                    'edit' => ['admin', 'manager'],
                ],
                'multivalued' => false,
                'annotations' => [
                    'inputType' => 'text',
                    'ui' => [
                        'section' => 'metadata',
                    ],
                    'required' => true,
                ],
            ],
        );

        self::assertSame('external-user-id', $dto->getName());
        self::assertSame('External user id', $dto->getDisplayName());
        self::assertSame(['admin', 'manager'], $dto->getPermissions()['view']);
        self::assertSame(['admin', 'manager'], $dto->getPermissions()['edit']);
        self::assertFalse($dto->isMultivalued());
        self::assertTrue($dto->isRequired());
        self::assertSame(['admin'], $dto->getRequired()?->getRoles());
        self::assertSame(InputType::TEXT, $dto->getAnnotations()->getInputType());
        self::assertSame(['section' => 'metadata'], $dto->getAnnotations()->get('ui'));
        self::assertTrue((bool) $dto->getAnnotations()->get('required'));
        self::assertTrue($dto->hasValidator(AttributeValidatorType::LENGTH));
        self::assertSame(
            [
                'min' => '3',
                'max' => '255',
            ],
            $dto->getValidations()['length'] ?? null,
        );
        self::assertSame(
            [
                'enabled' => true,
            ],
            $dto->getValidations()['custom-validator'] ?? null,
        );
        // "Attribute group" and "Enabled when" are typed; only genuinely unknown fields stay in extra.
        self::assertSame('user-metadata', $dto->getGroup());
        self::assertSame(['openid'], $dto->getSelector()?->getScopes());
        self::assertFalse($dto->isAlwaysEnabled());
        self::assertSame(['defaultValue' => 'generated'], $dto->getExtra());

        self::assertSame(
            [
                'defaultValue' => 'generated',
                'name' => 'external-user-id',
                'validations' => [
                    'length' => [
                        'min' => '3',
                        'max' => '255',
                    ],
                    'custom-validator' => [
                        'enabled' => true,
                    ],
                ],
                'permissions' => [
                    'view' => ['admin', 'manager'],
                    'edit' => ['admin', 'manager'],
                ],
                'multivalued' => false,
                'annotations' => [
                    'inputType' => 'text',
                    'ui' => [
                        'section' => 'metadata',
                    ],
                    'required' => true,
                ],
                'required' => [
                    'roles' => ['admin'],
                ],
                'displayName' => 'External user id',
                'group' => 'user-metadata',
                'selector' => [
                    'scopes' => ['openid'],
                ],
            ],
            $dto->toArray(),
        );
    }

    public function testInvalidNameThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new AttributeDto(name: '');
    }

    public function testInvalidPermissionValueTypeThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);

        AttributeDto::fromArray(
            [
                'name' => 'external-user-id',
                'permissions' => [
                    'view' => ['admin'],
                    'edit' => [null],
                ],
            ],
        );
    }

    public function testWithPreservedUnknownFieldsFromKeepsExistingUnknownData(): void
    {
        $current = AttributeDto::fromArray(
            [
                'name' => 'external-user-id',
                'permissions' => [
                    'view' => ['admin'],
                    'edit' => ['admin'],
                ],
                'required' => [
                    'roles' => ['admin'],
                ],
                'validations' => [
                    'custom-validator' => [
                        'flag' => true,
                    ],
                ],
            ],
        );

        $updated = (new AttributeDto(
            name: 'external-user-id',
            displayName: 'External user id',
            permissions: [
                'view' => ['admin'],
                'edit' => ['admin'],
            ],
            required: new AttributeRequiredDto(
                roles: ['manager'],
            ),
        ))->withPreservedUnknownFieldsFrom($current);

        self::assertSame(
            [],
            $updated->getExtra(),
        );
        self::assertSame(['manager'], $updated->getRequired()?->getRoles());
        self::assertSame(
            [
                'custom-validator' => [
                    'flag' => true,
                ],
            ],
            $updated->getValidations(),
        );
    }

    public function testValidatorsAreHydratedIntoTypedDtos(): void
    {
        $dto = AttributeDto::fromArray(
            [
                'name' => 'external-user-id',
                'validations' => [
                    'length' => ['min' => 3, 'max' => 64],
                    'custom-validator' => ['flag' => true],
                ],
            ],
        );

        $length = $dto->getValidator(AttributeValidatorType::LENGTH);
        self::assertInstanceOf(LengthValidatorDto::class, $length);
        self::assertSame(3, $length->getMin());
        self::assertSame(64, $length->getMax());

        self::assertTrue($dto->hasValidator(AttributeValidatorType::LENGTH));
        self::assertTrue($dto->hasValidator('custom-validator'));
        self::assertFalse($dto->hasValidator(AttributeValidatorType::EMAIL));
        self::assertNull($dto->getValidator(AttributeValidatorType::EMAIL));
    }

    public function testWithValidatorDeclaresAValidatorOnAnAttributeWithoutAny(): void
    {
        $dto = new AttributeDto(name: 'external-user-id')
            ->withValidator(new LengthValidatorDto(min: 3, max: 64));

        self::assertSame(['length' => ['min' => 3, 'max' => 64]], $dto->getValidations());
        self::assertSame('external-user-id', $dto->getName());
    }

    public function testWithValidatorReplacesTheSameTypeAndKeepsEverythingElse(): void
    {
        $dto = AttributeDto::fromArray(
            [
                'name' => 'external-user-id',
                'displayName' => 'External user id',
                'group' => 'user-metadata',
                'multivalued' => true,
                'annotations' => ['inputType' => 'text'],
                'required' => ['roles' => ['admin']],
                'permissions' => ['view' => ['admin'], 'edit' => ['admin']],
                'validations' => [
                    'length' => ['min' => 3],
                    'custom-validator' => ['flag' => true],
                ],
            ],
        )->withValidator(new LengthValidatorDto(min: 5, max: 10));

        self::assertSame(
            [
                'length' => ['min' => 5, 'max' => 10],
                'custom-validator' => ['flag' => true],
            ],
            $dto->getValidations(),
        );
        self::assertSame('External user id', $dto->getDisplayName());
        self::assertTrue($dto->isMultivalued());
        self::assertSame(['inputType' => 'text'], $dto->getAnnotations()->toKeycloakArray());
        self::assertSame(['admin'], $dto->getRequired()?->getRoles());
        self::assertSame(['view' => ['admin'], 'edit' => ['admin']], $dto->getPermissions());
        self::assertSame('user-metadata', $dto->getGroup());
        self::assertSame([], $dto->getExtra());
    }

    public function testWithoutValidatorRemovesOneAndIgnoresAnAbsentType(): void
    {
        $dto = AttributeDto::fromArray(
            [
                'name' => 'external-user-id',
                'validations' => [
                    'length' => ['min' => 3],
                    'email' => [],
                ],
            ],
        );

        self::assertSame(['email' => []], $dto->withoutValidator(AttributeValidatorType::LENGTH)->getValidations());
        self::assertSame(
            ['length' => ['min' => 3], 'email' => []],
            $dto->withoutValidator(AttributeValidatorType::PATTERN)->getValidations(),
        );
        self::assertSame([], new AttributeDto(name: 'x')->withoutValidator(AttributeValidatorType::LENGTH)
            ->getValidations());
    }

    public function testWithValidatorDoesNotMutateTheOriginal(): void
    {
        $dto = new AttributeDto(name: 'external-user-id');

        $dto->withValidator(new LengthValidatorDto(min: 3));

        self::assertSame([], $dto->getValidations());
    }

    public function testWithGroupMovesTheAttributeAndNullTakesItOutOfEveryGroup(): void
    {
        $dto = new AttributeDto(name: 'external-user-id');

        self::assertNull($dto->getGroup());
        self::assertSame('company', $dto->withGroup('company')->getGroup());
        self::assertNull($dto->withGroup('company')->withGroup(null)->getGroup());
        self::assertArrayNotHasKey('group', $dto->toArray());
        self::assertSame('company', $dto->withGroup('company')->toArray()['group'] ?? null);
    }

    /**
     * Keycloak validates the profile as one document and refuses an attribute that points at a group
     * which is gone, so "move out of the group" has to survive the lossless merge.
     */
    public function testGroupCanBeClearedThroughTheUpdateMerge(): void
    {
        $current = AttributeDto::fromArray(['name' => 'external-user-id', 'group' => 'company']);

        $cleared = $current->withGroup(null)->withPreservedUnknownFieldsFrom($current);

        self::assertNull($cleared->getGroup());
        self::assertArrayNotHasKey('group', $cleared->toArray());
    }

    public function testWithSelectorRestrictsAndLiftsEnabledWhen(): void
    {
        $dto = new AttributeDto(name: 'external-user-id');

        self::assertTrue($dto->isAlwaysEnabled());

        $restricted = $dto->withSelector(new AttributeSelectorDto(scopes: ['profile']));
        self::assertFalse($restricted->isAlwaysEnabled());
        self::assertSame(['profile'], $restricted->getSelector()?->getScopes());
        self::assertSame(['scopes' => ['profile']], $restricted->toArray()['selector'] ?? null);

        $lifted = $restricted->withSelector(null);
        self::assertTrue($lifted->isAlwaysEnabled());
        self::assertArrayNotHasKey('selector', $lifted->toArray());
    }

    /**
     * An empty selector means the same as none, and emitting it would serialize as [] instead of {},
     * which Keycloak refuses to parse.
     */
    public function testAnEmptySelectorIsNotSentToKeycloak(): void
    {
        $dto = new AttributeDto(name: 'external-user-id', selector: new AttributeSelectorDto());

        self::assertTrue($dto->isAlwaysEnabled());
        self::assertArrayNotHasKey('selector', $dto->toArray());
    }

    public function testAnEmptySelectorClearsAScopeRestrictionThroughTheUpdateMerge(): void
    {
        $current = AttributeDto::fromArray([
            'name' => 'external-user-id',
            'selector' => ['scopes' => ['profile'], 'futureField' => 'kept'],
        ]);

        $cleared = $current->withSelector(new AttributeSelectorDto())->withPreservedUnknownFieldsFrom($current);

        self::assertTrue($cleared->isAlwaysEnabled());
        self::assertSame(['futureField' => 'kept'], $cleared->getSelector()?->getExtra());
    }

    public function testWithersKeepTheGroupAndSelector(): void
    {
        $dto = new AttributeDto(
            name: 'external-user-id',
            group: 'company',
            selector: new AttributeSelectorDto(scopes: ['profile']),
        )->withValidator(new LengthValidatorDto(min: 3));

        self::assertSame('company', $dto->getGroup());
        self::assertSame(['profile'], $dto->getSelector()?->getScopes());
        self::assertSame(['length' => ['min' => 3]], $dto->getValidations());
    }

    /**
     * Every wither replaces exactly the field it names, and `null` clears rather than being read as
     * "leave this one alone" - a sentinel that silently turned withValidators(null) into a no-op.
     */
    public function testWithersClearTheFieldTheyAreGivenNullFor(): void
    {
        $dto = new AttributeDto(
            name: 'external-user-id',
            annotations: ['inputType' => 'text'],
            validators: new AttributeValidatorsDto([new LengthValidatorDto(min: 3)]),
            group: 'company',
            selector: new AttributeSelectorDto(scopes: ['profile']),
        );

        self::assertSame([], $dto->withValidators(null)->getValidations());
        self::assertNull($dto->withGroup(null)->getGroup());
        self::assertNull($dto->withSelector(null)->getSelector());

        // ... and leaves the other three alone while doing it.
        $withoutValidators = $dto->withValidators(null);
        self::assertSame('company', $withoutValidators->getGroup());
        self::assertSame(['profile'], $withoutValidators->getSelector()?->getScopes());
        self::assertSame(['inputType' => 'text'], $withoutValidators->getAnnotations()->toKeycloakArray());
    }

    public function testAnnotationWithersReplaceOnlyTheAnnotations(): void
    {
        $dto = new AttributeDto(
            name: 'external-user-id',
            annotations: ['inputType' => 'select', 'acme' => 'kept'],
            validators: new AttributeValidatorsDto([new LengthValidatorDto(min: 3)]),
            group: 'company',
        );

        $changed = $dto
            ->withAnnotation(AttributeAnnotation::INPUT_TYPE_ROWS, 4)
            ->withoutAnnotation(AttributeAnnotation::INPUT_TYPE);

        self::assertSame(['acme' => 'kept', 'inputTypeRows' => 4], $changed->getAnnotations()->toKeycloakArray());
        self::assertSame('company', $changed->getGroup());
        self::assertSame(['length' => ['min' => 3]], $changed->getValidations());
    }

    public function testAnnotationsDeclaredAsAnArrayAreValidated(): void
    {
        $this->expectException(AssertionFailedException::class);

        new AttributeDto(name: 'external-user-id', annotations: ['inputType' => 'selectt']);
    }

    public function testAnnotationsHydratedFromKeycloakAreNotValidated(): void
    {
        $dto = AttributeDto::fromArray([
            'name' => 'external-user-id',
            'annotations' => ['inputType' => 'html5-week'],
        ]);

        self::assertSame('html5-week', $dto->getAnnotations()->getInputTypeValue());
        self::assertNull($dto->getAnnotations()->getInputType());
        self::assertSame(['inputType' => 'html5-week'], $dto->toArray()['annotations']);
    }

    /**
     * Removing a validator has to survive the read-modify-write merge, or withoutValidator() is a
     * lie: the realm's copy would simply put the removed validator back.
     */
    public function testRemovingAValidatorSurvivesTheUpdateMerge(): void
    {
        $current = AttributeDto::fromArray([
            'name' => 'external-user-id',
            'validations' => ['length' => ['min' => 3], 'email' => []],
        ]);

        $updated = $current
            ->withoutValidator(AttributeValidatorType::LENGTH)
            ->withPreservedUnknownFieldsFrom($current);

        self::assertSame(['email' => []], $updated->getValidations());
    }

    public function testClearingEveryValidatorSurvivesTheUpdateMerge(): void
    {
        $current = AttributeDto::fromArray([
            'name' => 'external-user-id',
            'validations' => ['length' => ['min' => 3]],
        ]);

        $cleared = $current->withValidators(new AttributeValidatorsDto())->withPreservedUnknownFieldsFrom($current);

        self::assertSame([], $cleared->getValidations());
    }

    /**
     * An attribute built without validators does not state anything about them, so the realm keeps
     * the ones it has.
     */
    public function testValidatorsOfTheRealmAreKeptWhenTheCallerDoesNotManageThem(): void
    {
        $current = AttributeDto::fromArray([
            'name' => 'external-user-id',
            'validations' => ['length' => ['min' => 3], 'custom-validator' => ['flag' => true]],
        ]);

        $updated = new AttributeDto(name: 'external-user-id', displayName: 'Renamed')
            ->withPreservedUnknownFieldsFrom($current);

        self::assertSame(
            ['length' => ['min' => 3], 'custom-validator' => ['flag' => true]],
            $updated->getValidations(),
        );
        self::assertSame('Renamed', $updated->getDisplayName());
    }
    public function testWithRequiredSetsReplacesAndRemovesTheRuleKeepingEverythingElse(): void
    {
        $attribute = AttributeDto::fromArray([
            'name' => 'external-user-id',
            'displayName' => 'External user id',
            'permissions' => ['view' => ['admin'], 'edit' => ['admin']],
            'unknownField' => 'kept',
        ]);

        $required = $attribute->withRequired(new AttributeRequiredDto(roles: ['admin']));
        self::assertSame(['roles' => ['admin']], $required->toArray()['required']);

        $replaced = $required->withRequired(new AttributeRequiredDto(scopes: ['profile']));
        self::assertSame(['scopes' => ['profile']], $replaced->toArray()['required']);

        $removed = $replaced->withRequired(null);
        self::assertArrayNotHasKey('required', $removed->toArray());
        self::assertNull($removed->getRequired());

        self::assertSame('kept', $removed->toArray()['unknownField']);
        self::assertSame('External user id', $removed->getDisplayName());
        self::assertSame(['view' => ['admin'], 'edit' => ['admin']], $removed->getPermissions());
        self::assertArrayNotHasKey('required', $attribute->toArray(), 'the original is not changed');
    }

    public function testWithPermissionsReplacesPermissionsAndKeepsEverythingElse(): void
    {
        $current = AttributeDto::fromArray([
            'name' => 'external-user-id',
            'displayName' => 'External user id',
            'permissions' => ['view' => ['admin', 'user'], 'edit' => ['admin', 'user']],
            'validations' => ['length' => ['min' => 3]],
            'custom-field' => 'kept',
        ]);

        $updated = $current->withPermissions(['view' => ['admin', 'user'], 'edit' => ['admin']]);

        self::assertSame(['view' => ['admin', 'user'], 'edit' => ['admin']], $updated->getPermissions());
        self::assertSame(['view' => ['admin', 'user'], 'edit' => ['admin', 'user']], $current->getPermissions());
        self::assertSame('External user id', $updated->getDisplayName());
        self::assertSame(['length' => ['min' => 3]], $updated->getValidations());
        self::assertSame('kept', $updated->toArray()['custom-field']);
    }

    public function testReplacedPermissionsSurviveTheUpdateMerge(): void
    {
        $current = AttributeDto::fromArray([
            'name' => 'external-user-id',
            'permissions' => ['view' => ['admin', 'user'], 'edit' => ['admin', 'user']],
        ]);

        $updated = $current
            ->withPermissions(['view' => ['admin', 'user'], 'edit' => ['admin']])
            ->withPreservedUnknownFieldsFrom($current);

        self::assertSame(['admin'], $updated->getPermissions()['edit']);
    }

    public function testWithPermissionsRejectsAMissingKey(): void
    {
        $this->expectException(InvalidArgumentException::class);

        /** @phpstan-ignore argument.type (the missing key is the point of the test) */
        new AttributeDto(name: 'external-user-id')->withPermissions(['view' => ['admin']]);
    }
}
