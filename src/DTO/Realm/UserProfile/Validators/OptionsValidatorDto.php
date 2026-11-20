<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators;

use Assert\Assert;

/**
 * Keycloak `options` validator: the value must be one of a fixed list of options.
 *
 * Config: `options` (required, Keycloak type `MultivaluedString`).
 */
final readonly class OptionsValidatorDto implements AttributeValidatorInterface
{
    use NormalizesValidatorConfig;

    /** @var list<string> */
    private const array KNOWN_KEYS = ['options'];

    /**
     * @param list<string> $options
     * @param array<string, mixed> $extra
     */
    public function __construct(
        private array $options,
        private array $extra = [],
    ) {
        Assert::that($this->options)->notEmpty('Validator config "options" must not be empty.');
        foreach ($this->options as $option) {
            Assert::that($option)->string()->notBlank('Validator config "options" must not contain blank values.');
        }
        self::assertOptionalStringList($this->options, 'options');
        self::assertExtra($this->extra, self::KNOWN_KEYS);
    }

    /**
     * @return list<string>
     */
    public function getOptions(): array
    {
        return $this->options;
    }

    public function allows(string $value): bool
    {
        return in_array($value, $this->options, true);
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
        return AttributeValidatorType::OPTIONS->value;
    }

    #[\Override]
    public function getKnownType(): AttributeValidatorType
    {
        return AttributeValidatorType::OPTIONS;
    }

    /**
     * @return array<string, mixed>
     */
    #[\Override]
    public function getConfig(): array
    {
        return self::encodeConfig(
            [
                'options' => $this->options,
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
        $options = self::readStringList($config, 'options');
        Assert::that($options)->notNull('Validator config "options" is required.');

        /** @var list<string> $options */
        return new self(
            options: $options,
            extra: self::readExtra($config, self::KNOWN_KEYS),
        );
    }
}
