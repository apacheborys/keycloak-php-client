<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators;

/**
 * Keycloak `multivalued` validator: checks how many values a multivalued attribute holds.
 *
 * Config: `min`, `max` (sizes, not value lengths).
 */
final readonly class MultivaluedValidatorDto implements AttributeValidatorInterface
{
    use NormalizesValidatorConfig;

    /** @var list<string> */
    private const array KNOWN_KEYS = ['min', 'max'];

    /**
     * @param array<string, mixed> $extra
     */
    public function __construct(
        private int|string|null $min = null,
        private int|string|null $max = null,
        private array $extra = [],
    ) {
        self::assertIntegerish($this->min, 'min');
        self::assertIntegerish($this->max, 'max');
        self::assertNotNegative($this->min, 'min');
        self::assertNotNegative($this->max, 'max');
        self::assertRange($this->min, $this->max);
        self::assertExtra($this->extra, self::KNOWN_KEYS);
    }

    public function getMin(): ?int
    {
        return self::toInt($this->min);
    }

    public function getMax(): ?int
    {
        return self::toInt($this->max);
    }

    /**
     * @return array<string, mixed>
     */
    public function getExtra(): array
    {
        return $this->extra;
    }

    #[\Override]
    public function getType(): string
    {
        return AttributeValidatorType::MULTIVALUED->value;
    }

    #[\Override]
    public function getKnownType(): AttributeValidatorType
    {
        return AttributeValidatorType::MULTIVALUED;
    }

    /**
     * @return array<string, mixed>
     */
    #[\Override]
    public function getConfig(): array
    {
        return self::encodeConfig(
            [
                'min' => $this->min,
                'max' => $this->max,
            ],
            $this->extra,
        );
    }

    /**
     * @return array{type: string, config: array<string, mixed>}
     */
    #[\Override]
    public function toArray(): array
    {
        return [
            'type' => $this->getType(),
            'config' => $this->getConfig(),
        ];
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function fromConfig(array $config): self
    {
        return new self(
            min: self::readIntegerish($config, 'min'),
            max: self::readIntegerish($config, 'max'),
            extra: self::readExtra($config, self::KNOWN_KEYS),
        );
    }
}
