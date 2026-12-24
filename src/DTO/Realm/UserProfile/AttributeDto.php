<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile;

use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Annotations\AttributeAnnotation;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Annotations\AttributeAnnotationsDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\AttributeValidatorInterface;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\AttributeValidatorType;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\AttributeValidatorsDto;
use Assert\Assert;

final readonly class AttributeDto
{
    private AttributeAnnotationsDto $annotations;

    /**
     * @param array{view: list<string>, edit: list<string>} $permissions
     * @param AttributeAnnotationsDto|array<string, mixed> $annotations an array
     *        is read as a declaration and validated; pass an AttributeAnnotationsDto built with
     *        fromKeycloakArray() to carry values this library does not model
     * @param array<string, mixed> $extra
     */
    public function __construct(
        private string $name,
        private ?string $displayName = null,
        private array $permissions = ['view' => [], 'edit' => []],
        private bool $multivalued = false,
        AttributeAnnotationsDto|array $annotations = [],
        private ?AttributeRequiredDto $required = null,
        private ?AttributeValidatorsDto $validators = null,
        private ?string $group = null,
        private ?AttributeSelectorDto $selector = null,
        private array $extra = [],
    ) {
        Assert::that($this->name)->string()->notBlank();

        if ($this->displayName !== null) {
            Assert::that($this->displayName)->string()->notBlank();
        }

        if ($this->group !== null) {
            // Keycloak rejects an attribute referencing a group the user profile does not declare.
            Assert::that($this->group)->string()->notBlank();
        }

        Assert::that($this->permissions)->keyExists('view');
        Assert::that($this->permissions)->keyExists('edit');
        Assert::that($this->permissions['view'])->isArray();
        Assert::that($this->permissions['edit'])->isArray();

        foreach ($this->permissions['view'] as $permission) {
            Assert::that($permission)->string()->notBlank();
        }

        foreach ($this->permissions['edit'] as $permission) {
            Assert::that($permission)->string()->notBlank();
        }

        $this->annotations = $annotations instanceof AttributeAnnotationsDto
            ? $annotations
            : AttributeAnnotationsDto::of($annotations);

        foreach ($this->extra as $key => $value) {
            Assert::that($key)->string()->notBlank();
            $_ = $value;
        }
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getDisplayName(): ?string
    {
        return $this->displayName;
    }

    /**
     * @return array{view: list<string>, edit: list<string>}
     */
    public function getPermissions(): array
    {
        return $this->permissions;
    }

    public function isMultivalued(): bool
    {
        return $this->multivalued;
    }

    public function getAnnotations(): AttributeAnnotationsDto
    {
        return $this->annotations;
    }

    /**
     * Sets one annotation, replacing an existing value of the same key.
     */
    public function withAnnotation(AttributeAnnotation|string $annotation, mixed $value): self
    {
        return $this->withAnnotations($this->annotations->with($annotation, $value));
    }

    /**
     * Removes one annotation; removing an absent key is a no-op.
     */
    public function withoutAnnotation(AttributeAnnotation|string $annotation): self
    {
        return $this->withAnnotations($this->annotations->without($annotation));
    }

    public function withAnnotations(AttributeAnnotationsDto $annotations): self
    {
        return $this->copy($annotations, $this->validators, $this->group, $this->selector);
    }

    public function getValidators(): ?AttributeValidatorsDto
    {
        return $this->validators;
    }

    public function getRequired(): ?AttributeRequiredDto
    {
        return $this->required;
    }

    /**
     * Name of the user-profile group this attribute is shown in ("Attribute group" in the console).
     */
    public function getGroup(): ?string
    {
        return $this->group;
    }

    /**
     * "Enabled when": the client scopes that make this attribute available, if restricted.
     */
    public function getSelector(): ?AttributeSelectorDto
    {
        return $this->selector;
    }

    public function isAlwaysEnabled(): bool
    {
        return $this->selector === null || $this->selector->isAlways();
    }

    public function isRequired(): bool
    {
        return $this->required !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function getExtra(): array
    {
        return $this->extra;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function getValidations(): array
    {
        if ($this->validators === null) {
            return [];
        }

        return $this->validators->toKeycloakArray();
    }

    public function hasValidator(AttributeValidatorType|string $type): bool
    {
        return $this->validators?->has($type) ?? false;
    }

    public function getValidator(AttributeValidatorType|string $type): ?AttributeValidatorInterface
    {
        return $this->validators?->get($type);
    }

    /**
     * Declares a validator on this attribute, replacing an existing one of the same type.
     */
    public function withValidator(AttributeValidatorInterface $validator): self
    {
        return $this->withValidators(
            validators: ($this->validators ?? new AttributeValidatorsDto())->with($validator),
        );
    }

    /**
     * Removes the validator of that type; removing an absent type is a no-op.
     */
    public function withoutValidator(AttributeValidatorType|string $type): self
    {
        if ($this->validators === null) {
            return $this;
        }

        return $this->withValidators(validators: $this->validators->without($type));
    }

    /**
     * Replaces every validator of the attribute; `null` removes them all.
     */
    public function withValidators(?AttributeValidatorsDto $validators): self
    {
        return $this->copy($this->annotations, $validators, $this->group, $this->selector);
    }

    /**
     * Moves the attribute into a user-profile group, or out of every group with `null`.
     * The group must exist in the same user profile; Keycloak rejects an unknown one.
     */
    public function withGroup(?string $group): self
    {
        return $this->copy($this->annotations, $this->validators, $group, $this->selector);
    }

    /**
     * Restricts "Enabled when" to the given client scopes, or lifts the restriction with `null`.
     */
    public function withSelector(?AttributeSelectorDto $selector): self
    {
        return $this->copy($this->annotations, $this->validators, $this->group, $selector);
    }

    /**
     * Replaces who may view and edit the attribute.
     *
     * @param array{view: list<string>, edit: list<string>} $permissions
     */
    public function withPermissions(array $permissions): self
    {
        return new self(
            name: $this->name,
            displayName: $this->displayName,
            permissions: $permissions,
            multivalued: $this->multivalued,
            annotations: $this->annotations,
            required: $this->required,
            validators: $this->validators,
            group: $this->group,
            selector: $this->selector,
            extra: $this->extra,
        );
    }

    /**
     * Makes the attribute required by the given rule, or optional with `null`.
     */
    public function withRequired(?AttributeRequiredDto $required): self
    {
        return new self(
            name: $this->name,
            displayName: $this->displayName,
            permissions: $this->permissions,
            multivalued: $this->multivalued,
            annotations: $this->annotations,
            required: $required,
            validators: $this->validators,
            group: $this->group,
            selector: $this->selector,
            extra: $this->extra,
        );
    }

    /**
     * Copies the attribute with the four fields the withers replace. Every value is passed
     * explicitly, so `null` always means `null` and never "leave this one alone" - clearing a field
     * has to work, or `withGroup(null)` would be unable to move an attribute out of its group.
     */
    private function copy(
        AttributeAnnotationsDto $annotations,
        ?AttributeValidatorsDto $validators,
        ?string $group,
        ?AttributeSelectorDto $selector,
    ): self {
        return new self(
            name: $this->name,
            displayName: $this->displayName,
            permissions: $this->permissions,
            multivalued: $this->multivalued,
            annotations: $annotations,
            required: $this->required,
            validators: $validators,
            group: $group,
            selector: $selector,
            extra: $this->extra,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = $this->extra;
        $data['name'] = $this->name;
        $data['validations'] = $this->getValidations();
        $data['permissions'] = $this->permissions;
        $data['multivalued'] = $this->multivalued;
        $data['annotations'] = $this->annotations->toKeycloakArray();
        if ($this->required !== null) {
            $data['required'] = $this->required->toArray();
        } else {
            unset($data['required']);
        }

        if ($this->displayName !== null) {
            $data['displayName'] = $this->displayName;
        } else {
            unset($data['displayName']);
        }

        if ($this->group !== null) {
            $data['group'] = $this->group;
        } else {
            unset($data['group']);
        }

        // An empty selector means "no scope restriction", which is what an absent selector means.
        // Emitting it would also serialize as [] rather than {}, which Keycloak refuses to parse.
        $selector = $this->selector?->toArray() ?? [];
        if ($selector !== []) {
            $data['selector'] = $selector;
        } else {
            unset($data['selector']);
        }

        return $data;
    }

    public function withPreservedUnknownFieldsFrom(self $attribute): self
    {
        return new self(
            name: $this->name,
            displayName: $this->displayName,
            permissions: $this->permissions,
            multivalued: $this->multivalued,
            annotations: $this->annotations,
            required: self::mergeRequired(
                current: $attribute->required,
                updated: $this->required,
            ),
            validators: self::mergeValidators(
                current: $attribute->validators,
                updated: $this->validators,
            ),
            group: $this->group,
            selector: self::mergeSelector(
                current: $attribute->selector,
                updated: $this->selector,
            ),
            extra: array_replace($attribute->extra, $this->extra),
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        Assert::that($data)->keyExists('name');
        Assert::that($data['name'])->string()->notBlank();

        /** @var string $name */
        $name = $data['name'];

        $validations = self::normalizeValidations(data: $data['validations'] ?? []);
        $permissions = self::normalizePermissions(data: $data['permissions'] ?? ['view' => [], 'edit' => []]);
        $annotations = AttributeAnnotationsDto::fromKeycloakArray(
            annotations: self::normalizeAnnotations(data: $data['annotations'] ?? []),
        );
        $required = self::normalizeRequired(data: $data);

        return new self(
            name: $name,
            displayName: is_string($data['displayName'] ?? null) ? $data['displayName'] : null,
            permissions: $permissions,
            multivalued: (bool) ($data['multivalued'] ?? false),
            annotations: $annotations,
            required: $required,
            validators: $validations === [] ? null : AttributeValidatorsDto::fromKeycloakArray($validations),
            group: is_string($data['group'] ?? null) && $data['group'] !== '' ? $data['group'] : null,
            selector: self::normalizeSelector(data: $data),
            extra: self::extractExtra(data: $data),
        );
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function normalizeValidations(mixed $data): array
    {
        Assert::that($data)->isArray();
        /** @var array<int|string, mixed> $data */

        $validations = [];
        foreach ($data as $validator => $options) {
            Assert::that($validator)->string()->notBlank();
            Assert::that($options)->isArray();

            /** @var string $validator */
            /** @var array<string, mixed> $options */
            $validations[$validator] = $options;
        }

        return $validations;
    }

    /**
     * @return array{view: list<string>, edit: list<string>}
     */
    private static function normalizePermissions(mixed $data): array
    {
        Assert::that($data)->isArray();
        /** @var array<int|string, mixed> $data */

        $view = self::normalizePermissionList(data: $data['view'] ?? []);
        $edit = self::normalizePermissionList(data: $data['edit'] ?? []);

        return [
            'view' => $view,
            'edit' => $edit,
        ];
    }

    /**
     * @return list<string>
     */
    private static function normalizePermissionList(mixed $data): array
    {
        Assert::that($data)->isArray();
        /** @var array<int, mixed> $data */

        $permissions = [];
        foreach ($data as $permission) {
            Assert::that($permission)->string()->notBlank();
            /** @var string $permission */
            $permissions[] = $permission;
        }

        return $permissions;
    }

    /**
     * @return array<string, mixed>
     */
    private static function normalizeAnnotations(mixed $data): array
    {
        Assert::that($data)->isArray();
        /** @var array<int|string, mixed> $data */

        $annotations = [];
        foreach ($data as $key => $value) {
            Assert::that($key)->string()->notBlank();
            /** @var string $key */
            $annotations[$key] = $value;
        }

        return $annotations;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private static function extractExtra(array $data): array
    {
        unset(
            $data['name'],
            $data['displayName'],
            $data['validations'],
            $data['permissions'],
            $data['multivalued'],
            $data['annotations'],
            $data['required'],
            $data['group'],
            $data['selector'],
        );

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function normalizeRequired(array $data): ?AttributeRequiredDto
    {
        if (!array_key_exists('required', $data) || $data['required'] === null) {
            return null;
        }

        Assert::that($data['required'])->isArray();
        /** @var array<string, mixed> $required */
        $required = $data['required'];

        return AttributeRequiredDto::fromArray($required);
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function normalizeSelector(array $data): ?AttributeSelectorDto
    {
        if (!array_key_exists('selector', $data) || $data['selector'] === null) {
            return null;
        }

        Assert::that($data['selector'])->isArray();
        /** @var array<string, mixed> $selector */
        $selector = $data['selector'];

        return AttributeSelectorDto::fromArray($selector);
    }

    private static function mergeSelector(
        ?AttributeSelectorDto $current,
        ?AttributeSelectorDto $updated,
    ): ?AttributeSelectorDto {
        if ($current === null) {
            return $updated;
        }

        if ($updated === null) {
            return $current;
        }

        return $updated->withPreservedUnknownFieldsFrom(selector: $current);
    }

    /**
     * `null` means the caller does not manage validators, so the realm's are kept. A collection,
     * even an empty one, is the complete set the caller wants - otherwise withoutValidator() could
     * not remove anything, because the removed type would be restored from the realm's copy.
     */
    private static function mergeValidators(
        ?AttributeValidatorsDto $current,
        ?AttributeValidatorsDto $updated,
    ): ?AttributeValidatorsDto {
        return $updated ?? $current;
    }

    private static function mergeRequired(
        ?AttributeRequiredDto $current,
        ?AttributeRequiredDto $updated,
    ): ?AttributeRequiredDto {
        if ($current === null) {
            return $updated;
        }

        if ($updated === null) {
            return $current;
        }

        return $updated->withPreservedUnknownFieldsFrom(required: $current);
    }
}
