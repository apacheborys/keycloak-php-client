<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators;

use Assert\Assert;

/**
 * The validators of one user-profile attribute.
 *
 * Keycloak stores them as a JSON object keyed by validator type (`validations: {"length": {...}}`),
 * so an attribute holds at most one validator per type. This DTO enforces the same invariant:
 * constructing it with two validators of the same type is a programming error, and {@see self::with()}
 * replaces by type. Insertion order is preserved.
 */
final readonly class AttributeValidatorsDto
{
    /** @var array<string, AttributeValidatorInterface> */
    private array $validators;

    /**
     * @param list<AttributeValidatorInterface> $validators
     */
    public function __construct(array $validators = [])
    {
        $byType = [];
        foreach ($validators as $validator) {
            Assert::that($validator)->isInstanceOf(AttributeValidatorInterface::class);
            $type = $validator->getType();
            Assert::that($byType)->keyNotExists(
                $type,
                sprintf('Attribute validator "%s" is declared more than once.', $type),
            );
            $byType[$type] = $validator;
        }

        $this->validators = $byType;
    }

    /**
     * @return list<AttributeValidatorInterface>
     */
    public function getValidators(): array
    {
        return array_values($this->validators);
    }

    public function isEmpty(): bool
    {
        return $this->validators === [];
    }

    public function count(): int
    {
        return count($this->validators);
    }

    public function has(AttributeValidatorType|string $type): bool
    {
        return array_key_exists(self::typeValue($type), $this->validators);
    }

    public function get(AttributeValidatorType|string $type): ?AttributeValidatorInterface
    {
        return $this->validators[self::typeValue($type)] ?? null;
    }

    /**
     * Adds the validator, replacing an existing one of the same type.
     */
    public function with(AttributeValidatorInterface $validator): self
    {
        $validators = $this->validators;
        $validators[$validator->getType()] = $validator;

        return new self(array_values($validators));
    }

    /**
     * Removes the validator of that type; removing an absent type is a no-op.
     */
    public function without(AttributeValidatorType|string $type): self
    {
        $validators = $this->validators;
        unset($validators[self::typeValue($type)]);

        return new self(array_values($validators));
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function toKeycloakArray(): array
    {
        $result = [];
        foreach ($this->validators as $type => $validator) {
            $result[$type] = $validator->getConfig();
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromKeycloakArray(array $data): self
    {
        $validators = [];
        foreach ($data as $validatorType => $config) {
            Assert::that($validatorType)->string()->notBlank();
            Assert::that($config)->isArray();

            /** @var string $validatorType */
            /** @var array<string, mixed> $config */
            $validators[] = AttributeValidatorFactory::fromTypeAndConfig(
                type: $validatorType,
                config: $config,
            );
        }

        return new self($validators);
    }

    private static function typeValue(AttributeValidatorType|string $type): string
    {
        return $type instanceof AttributeValidatorType ? $type->value : $type;
    }
}
