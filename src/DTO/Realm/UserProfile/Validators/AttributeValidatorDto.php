<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators;

use Assert\Assert;

/**
 * Generic, untyped validator.
 *
 * This is the fallback representation used by {@see AttributeValidatorFactory} for validator types
 * this library does not model as a dedicated DTO yet, and for configurations whose shape does not
 * match the typed DTO. It carries the configuration verbatim, so unknown validators always survive
 * a read-modify-write cycle on the user-profile document.
 *
 * Prefer a typed DTO (for example {@see LengthValidatorDto}) when declaring validators yourself.
 */
final readonly class AttributeValidatorDto implements AttributeValidatorInterface
{
    private string $type;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        AttributeValidatorType|string $type,
        private array $config = [],
    ) {
        $this->type = $type instanceof AttributeValidatorType ? $type->value : $type;

        Assert::that($this->type)->string()->notBlank();
        foreach ($this->config as $key => $_value) {
            Assert::that($key)->string()->notBlank();
        }
    }

    #[\Override]
    public function getType(): string
    {
        return $this->type;
    }

    #[\Override]
    public function getKnownType(): ?AttributeValidatorType
    {
        return AttributeValidatorType::tryFrom($this->type);
    }

    /**
     * @return array<string, mixed>
     */
    #[\Override]
    public function getConfig(): array
    {
        return $this->config;
    }

    /**
     * @return array{type: string, config: array<string, mixed>}
     */
    #[\Override]
    public function toArray(): array
    {
        return [
            'type' => $this->type,
            'config' => $this->config,
        ];
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function fromTypeAndConfig(string $type, array $config): self
    {
        return new self(
            type: $type,
            config: $config,
        );
    }
}
