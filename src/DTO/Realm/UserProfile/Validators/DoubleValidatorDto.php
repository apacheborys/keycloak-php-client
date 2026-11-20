<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators;

/**
 * Keycloak `double` validator: the value must be a number, optionally within a range.
 *
 * Config: `min`, `max`.
 */
final readonly class DoubleValidatorDto implements AttributeValidatorInterface
{
    use NormalizesValidatorConfig;

    /** @var list<string> */
    private const array KNOWN_KEYS = ['min', 'max'];

    /**
     * @param array<string, mixed> $extra
     */
    public function __construct(
        private int|float|string|null $min = null,
        private int|float|string|null $max = null,
        private array $extra = [],
    ) {
        self::assertNumeric($this->min, 'min');
        self::assertNumeric($this->max, 'max');
        self::assertRange($this->min, $this->max);
        self::assertExtra($this->extra, self::KNOWN_KEYS);
    }

    public function getMin(): ?float
    {
        return self::toFloat($this->min);
    }

    public function getMax(): ?float
    {
        return self::toFloat($this->max);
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
        return AttributeValidatorType::DOUBLE->value;
    }

    #[\Override]
    public function getKnownType(): AttributeValidatorType
    {
        return AttributeValidatorType::DOUBLE;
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
            min: self::readNumeric($config, 'min'),
            max: self::readNumeric($config, 'max'),
            extra: self::readExtra($config, self::KNOWN_KEYS),
        );
    }
}
