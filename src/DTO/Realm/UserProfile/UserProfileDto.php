<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile;

use Apacheborys\KeycloakPhpClient\ValueObject\AttributeRequirement;
use Assert\Assert;

final readonly class UserProfileDto
{
    /**
     * @param list<AttributeDto> $attributes
     * @param list<UserProfileGroupDto> $groups
     * @param array<string, mixed> $extra
     */
    public function __construct(
        private array $attributes = [],
        private array $groups = [],
        private array $extra = [],
    ) {
        foreach ($this->attributes as $attribute) {
            Assert::that($attribute)->isInstanceOf(AttributeDto::class);
        }

        foreach ($this->groups as $group) {
            Assert::that($group)->isInstanceOf(UserProfileGroupDto::class);
        }

        foreach ($this->extra as $key => $value) {
            Assert::that($key)->string()->notBlank();
            $_ = $value;
        }
    }

    /**
     * @return list<AttributeDto>
     */
    public function getAttributes(): array
    {
        return $this->attributes;
    }

    /**
     * @return list<UserProfileGroupDto>
     */
    public function getGroups(): array
    {
        return $this->groups;
    }

    /**
     * @return array<string, mixed>
     */
    public function getExtra(): array
    {
        return $this->extra;
    }

    public function hasAttribute(string $attributeName): bool
    {
        return array_any($this->attributes, fn($attribute) => $attribute->getName() === $attributeName);
    }

    public function getAttribute(string $attributeName): ?AttributeDto
    {
        foreach ($this->attributes as $attribute) {
            if ($attribute->getName() === $attributeName) {
                return $attribute;
            }
        }

        return null;
    }

    public function hasGroup(string $groupName): bool
    {
        return array_any(
            $this->groups,
            static fn(UserProfileGroupDto $group): bool => $group->getName() === $groupName,
        );
    }

    public function getGroup(string $groupName): ?UserProfileGroupDto
    {
        foreach ($this->groups as $group) {
            if ($group->getName() === $groupName) {
                return $group;
            }
        }

        return null;
    }

    /**
     * Attributes that declare the given group ("Attribute group" in the console).
     *
     * @return list<AttributeDto>
     */
    public function getAttributesOfGroup(string $groupName): array
    {
        return array_values(
            array_filter(
                $this->attributes,
                static fn(AttributeDto $attribute): bool => $attribute->getGroup() === $groupName,
            ),
        );
    }

    public function withAppendedGroup(UserProfileGroupDto $group): self
    {
        $groups = $this->groups;
        $groups[] = $group;

        return new self(
            attributes: $this->attributes,
            groups: $groups,
            extra: $this->extra,
        );
    }

    public function withUpdatedGroup(UserProfileGroupDto $group): self
    {
        $groups = [];
        $updated = false;

        foreach ($this->groups as $item) {
            if ($item->getName() === $group->getName()) {
                $groups[] = $group->withPreservedUnknownFieldsFrom(group: $item);
                $updated = true;
                continue;
            }

            $groups[] = $item;
        }

        if (!$updated) {
            throw new \RuntimeException(sprintf('User profile group "%s" was not found.', $group->getName()));
        }

        return new self(
            attributes: $this->attributes,
            groups: $groups,
            extra: $this->extra,
        );
    }

    public function withoutGroup(string $groupName): self
    {
        $groups = [];
        $deleted = false;

        foreach ($this->groups as $group) {
            if ($group->getName() === $groupName) {
                $deleted = true;
                continue;
            }

            $groups[] = $group;
        }

        if (!$deleted) {
            throw new \RuntimeException(sprintf('User profile group "%s" was not found.', $groupName));
        }

        return new self(
            attributes: $this->attributes,
            groups: $groups,
            extra: $this->extra,
        );
    }

    public function withAppendedAttribute(AttributeDto $attribute): self
    {
        $attributes = $this->attributes;
        $attributes[] = $attribute;

        return new self(
            attributes: $attributes,
            groups: $this->groups,
            extra: $this->extra,
        );
    }

    /**
     * Replaces the attribute of the same name, keeping what the caller does not manage (see
     * AttributeDto::withPreservedUnknownFieldsFrom()). A declared $requirement decides the
     * `required` rule explicitly: optional() removes it, required() replaces it keeping unknown
     * fields of the current rule.
     */
    public function withUpdatedAttribute(AttributeDto $attribute, ?AttributeRequirement $requirement = null): self
    {
        $attributes = [];
        $updated = false;

        foreach ($this->attributes as $item) {
            if ($item->getName() === $attribute->getName()) {
                $merged = $attribute->withPreservedUnknownFieldsFrom(attribute: $item);
                if ($requirement !== null) {
                    $rule = $requirement->getRule();
                    $current = $item->getRequired();
                    $merged = $merged->withRequired(
                        required: $rule !== null && $current !== null
                            ? $rule->withPreservedUnknownFieldsFrom(required: $current)
                            : $rule,
                    );
                }

                $attributes[] = $merged;
                $updated = true;
                continue;
            }

            $attributes[] = $item;
        }

        if (!$updated) {
            throw new \RuntimeException(sprintf('User profile attribute "%s" was not found.', $attribute->getName()));
        }

        return new self(
            attributes: $attributes,
            groups: $this->groups,
            extra: $this->extra,
        );
    }

    public function withoutAttribute(string $attributeName): self
    {
        $attributes = [];
        $deleted = false;

        foreach ($this->attributes as $attribute) {
            if ($attribute->getName() === $attributeName) {
                $deleted = true;
                continue;
            }

            $attributes[] = $attribute;
        }

        if (!$deleted) {
            throw new \RuntimeException(sprintf('User profile attribute "%s" was not found.', $attributeName));
        }

        return new self(
            attributes: $attributes,
            groups: $this->groups,
            extra: $this->extra,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = $this->extra;
        $data['attributes'] = array_map(
            static fn (AttributeDto $attribute): array => $attribute->toArray(),
            $this->attributes,
        );
        $data['groups'] = array_map(
            static fn (UserProfileGroupDto $group): array => $group->toArray(),
            $this->groups,
        );

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        /** @var mixed $rawAttributes */
        $rawAttributes = $data['attributes'] ?? [];
        Assert::that($rawAttributes)->isArray();
        /** @var array<int, mixed> $rawAttributes */
        $attributes = [];
        foreach ($rawAttributes as $item) {
            Assert::that($item)->isArray();
            /** @var array<string, mixed> $item */
            $attributes[] = AttributeDto::fromArray($item);
        }

        /** @var mixed $rawGroups */
        $rawGroups = $data['groups'] ?? [];
        Assert::that($rawGroups)->isArray();
        /** @var array<int, mixed> $rawGroups */
        $groups = [];
        foreach ($rawGroups as $item) {
            Assert::that($item)->isArray();
            /** @var array<string, mixed> $item */
            $groups[] = UserProfileGroupDto::fromArray($item);
        }

        return new self(
            attributes: $attributes,
            groups: $groups,
            extra: self::extractExtra(data: $data),
        );
    }

    /**
     * Encodes the document for Keycloak's PUT /users/profile endpoint.
     *
     * Keycloak models several fields as JSON objects (maps). PHP encodes an empty array as `[]`,
     * which Keycloak rejects with "Cannot parse the JSON" - and empty maps are common: built-in
     * validators such as `email` have an empty config `{}`. Those positions are emitted as `{}`.
     */
    public function toKeycloakJson(): string
    {
        $data = $this->toArray();

        $attributes = [];
        foreach ($this->attributes as $attribute) {
            $item = $attribute->toArray();

            $validations = [];
            foreach ($attribute->getValidations() as $validatorType => $config) {
                $validations[$validatorType] = self::objectIfEmpty($config);
            }
            $item['validations'] = self::objectIfEmpty($validations);
            $item['annotations'] = self::objectIfEmpty($attribute->getAnnotations()->toKeycloakArray());

            if (isset($item['required']) && $item['required'] === []) {
                $item['required'] = new \stdClass();
            }

            $attributes[] = $item;
        }
        $data['attributes'] = $attributes;

        $groups = [];
        foreach ($this->groups as $group) {
            $item = $group->toArray();
            $item['annotations'] = self::objectIfEmpty($group->getAnnotations());
            $groups[] = $item;
        }
        $data['groups'] = $groups;

        return json_encode(value: $data, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<mixed> $map
     * @return array<mixed>|\stdClass
     */
    private static function objectIfEmpty(array $map): array|\stdClass
    {
        return $map === [] ? new \stdClass() : $map;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private static function extractExtra(array $data): array
    {
        unset(
            $data['attributes'],
            $data['groups'],
        );

        return $data;
    }
}
