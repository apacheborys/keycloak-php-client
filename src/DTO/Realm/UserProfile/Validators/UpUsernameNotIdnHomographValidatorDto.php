<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators;

/**
 * Keycloak `up-username-not-idn-homograph` validator: rejects usernames mixing scripts (IDN homograph attack).
 *
 * Config: `error-message` (key of the message in the i18n bundle).
 */
final readonly class UpUsernameNotIdnHomographValidatorDto implements AttributeValidatorInterface
{
    use NormalizesValidatorConfig;

    /** @var list<string> */
    private const array KNOWN_KEYS = ['error-message'];

    /**
     * @param array<string, mixed> $extra
     */
    public function __construct(
        private ?string $errorMessage = null,
        private array $extra = [],
    ) {
        self::assertOptionalText($this->errorMessage, 'error-message');
        self::assertExtra($this->extra, self::KNOWN_KEYS);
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
        return AttributeValidatorType::UP_USERNAME_NOT_IDN_HOMOGRAPH->value;
    }

    #[\Override]
    public function getKnownType(): AttributeValidatorType
    {
        return AttributeValidatorType::UP_USERNAME_NOT_IDN_HOMOGRAPH;
    }

    /**
     * @return array<string, mixed>
     */
    #[\Override]
    public function getConfig(): array
    {
        return self::encodeConfig(
            [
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
        return new self(
            errorMessage: self::readString($config, 'error-message'),
            extra: self::readExtra($config, self::KNOWN_KEYS),
        );
    }
}
