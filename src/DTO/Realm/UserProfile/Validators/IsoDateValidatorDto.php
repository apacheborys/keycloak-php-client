<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators;

/**
 * Keycloak `iso-date` validator: the value must be a date in ISO-8601 format.
 *
 * This validator has no configuration options.
 */
final readonly class IsoDateValidatorDto implements AttributeValidatorInterface
{
    use NormalizesValidatorConfig;

    /** @var list<string> */
    private const array KNOWN_KEYS = [];

    /**
     * @param array<string, mixed> $extra
     */
    public function __construct(private array $extra = [])
    {
        self::assertExtra($this->extra, self::KNOWN_KEYS);
    }

    /**
     * @return array<string, mixed>
     */
    public function getExtra(): array
    {
        return $this->extra;
    }

    #[\Override]
    public function getKnownType(): AttributeValidatorType
    {
        return AttributeValidatorType::ISO_DATE;
    }

    /**
     * @return array<string, mixed>
     */
    #[\Override]
    public function getConfig(): array
    {
        return self::encodeConfig([], $this->extra);
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function fromConfig(array $config): self
    {
        return new self(extra: self::readExtra($config, self::KNOWN_KEYS));
    }
}
