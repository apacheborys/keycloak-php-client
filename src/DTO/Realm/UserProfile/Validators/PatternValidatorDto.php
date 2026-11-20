<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators;

use Assert\Assert;

/**
 * Keycloak `pattern` validator: the value must match a regular expression.
 *
 * Config: `pattern` (required), `error-message`.
 *
 * The pattern uses Java `Pattern` syntax, which is not the same dialect as PCRE, so this DTO only
 * checks that a pattern is present and not blank. Keycloak itself rejects an uncompilable pattern
 * when the user-profile document is saved.
 */
final readonly class PatternValidatorDto implements AttributeValidatorInterface
{
    use NormalizesValidatorConfig;

    /** @var list<string> */
    private const array KNOWN_KEYS = ['pattern', 'error-message'];

    /**
     * @param array<string, mixed> $extra
     */
    public function __construct(
        private string $pattern,
        private ?string $errorMessage = null,
        private array $extra = [],
    ) {
        Assert::that($this->pattern)->notBlank('Validator config "pattern" must not be blank.');
        self::assertOptionalText($this->errorMessage, 'error-message');
        self::assertExtra($this->extra, self::KNOWN_KEYS);
    }

    public function getPattern(): string
    {
        return $this->pattern;
    }

    public function getErrorMessage(): ?string
    {
        return $this->errorMessage;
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
        return AttributeValidatorType::PATTERN->value;
    }

    #[\Override]
    public function getKnownType(): AttributeValidatorType
    {
        return AttributeValidatorType::PATTERN;
    }

    /**
     * @return array<string, mixed>
     */
    #[\Override]
    public function getConfig(): array
    {
        return self::encodeConfig(
            [
                'pattern' => $this->pattern,
                'error-message' => $this->errorMessage,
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
        $pattern = self::readString($config, 'pattern');
        Assert::that($pattern)->notNull('Validator config "pattern" is required.');

        /** @var string $pattern */
        return new self(
            pattern: $pattern,
            errorMessage: self::readString($config, 'error-message'),
            extra: self::readExtra($config, self::KNOWN_KEYS),
        );
    }
}
