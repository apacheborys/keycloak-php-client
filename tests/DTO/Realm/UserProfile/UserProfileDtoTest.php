<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Tests\DTO\Realm\UserProfile;

use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\AttributeDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\AttributeRequiredDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\UserProfileDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\UserProfileGroupDto;
use Apacheborys\KeycloakPhpClient\ValueObject\AttributeRequirement;
use PHPUnit\Framework\TestCase;

final class UserProfileDtoTest extends TestCase
{
    public function testFromArrayToArrayAndAttributeOperations(): void
    {
        $dto = UserProfileDto::fromArray(
            [
                'unmanagedAttributePolicy' => 'ENABLED',
                'attributes' => [
                    [
                        'group' => 'user-metadata',
                        'name' => 'username',
                        'displayName' => '${username}',
                        'validations' => [],
                        'permissions' => ['view' => ['admin', 'user'], 'edit' => ['admin', 'user']],
                        'multivalued' => false,
                        'annotations' => [],
                    ],
                ],
                'groups' => [
                    [
                        'name' => 'user-metadata',
                        'displayHeader' => 'User metadata',
                        'displayDescription' => 'Attributes, which refer to user metadata',
                        'annotations' => [
                            'collapsed' => false,
                        ],
                    ],
                ],
            ],
        );

        self::assertCount(1, $dto->getAttributes());
        self::assertCount(1, $dto->getGroups());
        self::assertTrue($dto->hasAttribute('username'));
        self::assertSame(['unmanagedAttributePolicy' => 'ENABLED'], $dto->getExtra());

        $created = $dto->withAppendedAttribute(
            new AttributeDto(
                name: 'external-user-id',
                permissions: ['view' => ['admin'], 'edit' => ['admin']],
                required: new AttributeRequiredDto(
                    roles: ['admin'],
                ),
            ),
        );
        self::assertTrue($created->hasAttribute('external-user-id'));

        $createdFromServer = UserProfileDto::fromArray(
            [
                'unmanagedAttributePolicy' => 'ENABLED',
                'attributes' => [
                    [
                        'group' => 'user-metadata',
                        'name' => 'username',
                        'displayName' => '${username}',
                        'validations' => [],
                        'permissions' => ['view' => ['admin', 'user'], 'edit' => ['admin', 'user']],
                        'multivalued' => false,
                        'annotations' => [],
                    ],
                    [
                        'required' => [
                            'roles' => ['admin'],
                        ],
                        'selector' => [
                            'scopes' => ['openid'],
                        ],
                        'name' => 'external-user-id',
                        'validations' => [
                            'custom-validator' => [
                                'enabled' => true,
                            ],
                        ],
                        'permissions' => ['view' => ['admin'], 'edit' => ['admin']],
                        'multivalued' => false,
                        'annotations' => [],
                    ],
                ],
                'groups' => [
                    [
                        'name' => 'user-metadata',
                        'displayHeader' => 'User metadata',
                        'displayDescription' => 'Attributes, which refer to user metadata',
                        'annotations' => [
                            'collapsed' => false,
                        ],
                    ],
                ],
            ],
        );

        $updated = $createdFromServer->withUpdatedAttribute(
            new AttributeDto(
                name: 'external-user-id',
                displayName: 'External user id',
                permissions: ['view' => ['admin'], 'edit' => ['admin']],
                required: new AttributeRequiredDto(
                    roles: ['manager'],
                ),
            ),
        );
        self::assertTrue($updated->hasAttribute('external-user-id'));
        // "Enabled when" is typed now, so it is emitted with the other known fields, not from extra.
        self::assertSame(
            [
                'name' => 'external-user-id',
                'validations' => [
                    'custom-validator' => [
                        'enabled' => true,
                    ],
                ],
                'permissions' => ['view' => ['admin'], 'edit' => ['admin']],
                'multivalued' => false,
                'annotations' => [],
                'required' => [
                    'roles' => ['manager'],
                ],
                'displayName' => 'External user id',
                'selector' => [
                    'scopes' => ['openid'],
                ],
            ],
            $updated->getAttributes()[1]->toArray(),
        );

        $deleted = $updated->withoutAttribute('external-user-id');
        self::assertFalse($deleted->hasAttribute('external-user-id'));

        self::assertSame(
            [
                'unmanagedAttributePolicy' => 'ENABLED',
                'attributes' => [
                    [
                        'name' => 'username',
                        'validations' => [],
                        'permissions' => ['view' => ['admin', 'user'], 'edit' => ['admin', 'user']],
                        'multivalued' => false,
                        'annotations' => [],
                        'displayName' => '${username}',
                        'group' => 'user-metadata',
                    ],
                ],
                'groups' => [
                    [
                        'name' => 'user-metadata',
                        'displayHeader' => 'User metadata',
                        'displayDescription' => 'Attributes, which refer to user metadata',
                        'annotations' => [
                            'collapsed' => false,
                        ],
                    ],
                ],
            ],
            $dto->toArray(),
        );
    }

    public function testConstructorAcceptsTypedCollections(): void
    {
        $dto = new UserProfileDto(
            attributes: [new AttributeDto(name: 'username')],
            groups: [new UserProfileGroupDto(name: 'user-metadata')],
        );

        self::assertCount(1, $dto->getAttributes());
        self::assertCount(1, $dto->getGroups());
    }

    public function testToKeycloakJsonKeepsEmptyMapsAsJsonObjects(): void
    {
        // Shape taken from a stock Keycloak 26 realm: built-in validators carry an empty config.
        $json = <<<'JSON'
            {
              "attributes": [
                {
                  "name": "email",
                  "displayName": "${email}",
                  "validations": {"email": {}, "length": {"max": 255}},
                  "required": {"roles": ["user"]},
                  "permissions": {"view": ["admin", "user"], "edit": ["admin", "user"]},
                  "multivalued": false
                },
                {
                  "name": "external-user-id",
                  "validations": {},
                  "annotations": {},
                  "permissions": {"view": ["admin"], "edit": ["admin"]},
                  "multivalued": false
                }
              ],
              "groups": [{"name": "user-metadata", "displayHeader": "User metadata", "annotations": {}}]
            }
            JSON;
        $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        $encoded = UserProfileDto::fromArray($data)->toKeycloakJson();
        $decoded = json_decode($encoded, flags: JSON_THROW_ON_ERROR);
        self::assertInstanceOf(\stdClass::class, $decoded);

        $empty = new \stdClass();
        self::assertEquals($empty, self::node($decoded, 'attributes', 0, 'validations', 'email'));
        self::assertSame(255, self::node($decoded, 'attributes', 0, 'validations', 'length', 'max'));
        self::assertEquals($empty, self::node($decoded, 'attributes', 0, 'annotations'));
        self::assertEquals($empty, self::node($decoded, 'attributes', 1, 'validations'));
        self::assertEquals($empty, self::node($decoded, 'attributes', 1, 'annotations'));
        self::assertEquals($empty, self::node($decoded, 'groups', 0, 'annotations'));
    }

    /** Walks decoded JSON: an int key reads a list, a string key reads an object. */
    private static function node(mixed $node, int|string ...$keys): mixed
    {
        foreach ($keys as $key) {
            if (\is_int($key)) {
                self::assertIsArray($node);
                self::assertArrayHasKey($key, $node);
                $node = $node[$key];
            } else {
                self::assertInstanceOf(\stdClass::class, $node);
                self::assertObjectHasProperty($key, $node);
                $node = $node->{$key};
            }
        }

        return $node;
    }

    public function testGroupsAreReadAndLookedUpByName(): void
    {
        $profile = self::profileWithGroup();

        self::assertTrue($profile->hasGroup('company'));
        self::assertFalse($profile->hasGroup('absent'));
        self::assertSame('Company', $profile->getGroup('company')?->getDisplayHeader());
        self::assertNull($profile->getGroup('absent'));
    }

    public function testAttributesOfAGroupAreListed(): void
    {
        $profile = self::profileWithGroup();

        self::assertSame(
            ['department'],
            array_map(
                static fn(AttributeDto $attribute): string => $attribute->getName(),
                $profile->getAttributesOfGroup('company'),
            ),
        );
        self::assertSame([], $profile->getAttributesOfGroup('absent'));
    }

    public function testGroupIsAppendedUpdatedAndRemoved(): void
    {
        $profile = self::profileWithGroup()->withAppendedGroup(
            new UserProfileGroupDto(name: 'contact', displayHeader: 'Contact'),
        );

        self::assertTrue($profile->hasGroup('contact'));
        self::assertCount(2, $profile->getGroups());

        $updated = $profile->withUpdatedGroup(
            new UserProfileGroupDto(name: 'contact', displayHeader: 'Contact details'),
        );
        self::assertSame('Contact details', $updated->getGroup('contact')?->getDisplayHeader());

        $removed = $updated->withoutGroup('contact');
        self::assertFalse($removed->hasGroup('contact'));
        self::assertTrue($removed->hasGroup('company'));
    }

    public function testUpdatingAGroupPreservesItsUnknownFields(): void
    {
        $profile = UserProfileDto::fromArray([
            'groups' => [[
                'name' => 'company',
                'displayHeader' => 'Company',
                'annotations' => ['collapsed' => 'true'],
                'futureField' => 'kept',
            ]],
        ]);

        $updated = $profile->withUpdatedGroup(
            new UserProfileGroupDto(name: 'company', displayHeader: 'Company renamed'),
        );

        $group = $updated->getGroup('company');
        self::assertSame('Company renamed', $group?->getDisplayHeader());
        self::assertSame(['collapsed' => 'true'], $group->getAnnotations());
        self::assertSame(['futureField' => 'kept'], $group->getExtra());
    }

    public function testUpdatingOrRemovingAnAbsentGroupFails(): void
    {
        $profile = self::profileWithGroup();

        try {
            $profile->withUpdatedGroup(new UserProfileGroupDto(name: 'absent'));
            self::fail('Expected RuntimeException was not thrown.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('absent', $exception->getMessage());
        }

        try {
            $profile->withoutGroup('absent');
            self::fail('Expected RuntimeException was not thrown.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('absent', $exception->getMessage());
        }
    }

    private static function profileWithGroup(): UserProfileDto
    {
        return UserProfileDto::fromArray([
            'attributes' => [
                ['name' => 'department', 'group' => 'company'],
                ['name' => 'username'],
            ],
            'groups' => [['name' => 'company', 'displayHeader' => 'Company']],
        ]);
    }

    public function testDeclaredRequirementDecidesTheRuleOfAnUpdatedAttribute(): void
    {
        $profile = UserProfileDto::fromArray([
            'attributes' => [
                [
                    'name' => 'external-user-id',
                    'permissions' => ['view' => ['admin'], 'edit' => ['admin']],
                    'required' => ['roles' => ['admin', 'user'], 'customRequiredProperty' => 'kept'],
                ],
            ],
        ]);
        $attribute = new AttributeDto(
            name: 'external-user-id',
            permissions: ['view' => ['admin'], 'edit' => ['admin']],
        );
        $required = static fn(UserProfileDto $updated): mixed
            => $updated->getAttributes()[0]->toArray()['required'] ?? null;

        self::assertSame(
            ['customRequiredProperty' => 'kept', 'roles' => ['admin', 'user']],
            $required($profile->withUpdatedAttribute($attribute)),
            'no requirement declared: the realm keeps its rule',
        );
        self::assertNull(
            $required($profile->withUpdatedAttribute($attribute, AttributeRequirement::optional())),
            'optional() removes the rule',
        );
        self::assertSame(
            ['customRequiredProperty' => 'kept', 'roles' => ['admin']],
            $required($profile->withUpdatedAttribute(
                $attribute,
                AttributeRequirement::required(new AttributeRequiredDto(roles: ['admin'])),
            )),
            'required() replaces the rule, keeping unknown fields',
        );
    }
}
