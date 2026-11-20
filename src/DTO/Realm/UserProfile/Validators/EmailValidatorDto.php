<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators;

/**
 * Keycloak `email` validator: the value must be a well-formed email address.
 *
 * Config: `max-local-length` (Keycloak default: 64).
 */
final readonly class EmailValidatorDto implements AttributeValidatorInterface
{
    use NormalizesValidatorConfig;

    /** @var list<string> */
    private const array KNOWN_KEYS = ['max-local-length'];

    /**
     * @param array<string, mixed> $extra
     */
    public function __construct(
        private int|string|null $maxLocalLength = null,
        private array $extra = [],
    ) {
        self::assertIntegerish($this->maxLocalLength, 'max-local-length');
        self::assertNotNegative($this->maxLocalLength, 'max-local-length');
        self::assertExtra($this->extra, self::KNOWN_KEYS);
    }

    public function getMaxLocalLength(): ?int
    {
        return self::toInt($this->maxLocalLength);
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
        return AttributeValidatorType::EMAIL->value;
    }

    #[\Override]
    public function getKnownType(): AttributeValidatorType
    {
        return AttributeValidatorType::EMAIL;
    }

    /**
     * @return array<string, mixed>
     */
    #[\Override]
    public function getConfig(): array
    {
        return self::encodeConfig(
            [
                'max-local-length' => $this->maxLocalLength,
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
            maxLocalLength: self::readIntegerish($config, 'max-local-length'),
            extra: self::readExtra($config, self::KNOWN_KEYS),
        );
    }
}
