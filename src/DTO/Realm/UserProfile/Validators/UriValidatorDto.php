<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators;

/**
 * Keycloak `uri` validator: the value must be a URL.
 *
 * Config: `allowedSchemes` (Keycloak default: `http`, `https`), `allowFragment` (default: true),
 * `requireValidUrl` (default: true). Unlike most validators, these keys are camelCase in Keycloak.
 */
final readonly class UriValidatorDto implements AttributeValidatorInterface
{
    use NormalizesValidatorConfig;

    /** @var list<string> */
    private const array KNOWN_KEYS = ['allowedSchemes', 'allowFragment', 'requireValidUrl'];

    /**
     * @param list<string>|null $allowedSchemes
     * @param array<string, mixed> $extra
     */
    public function __construct(
        private ?array $allowedSchemes = null,
        private bool|string|null $allowFragment = null,
        private bool|string|null $requireValidUrl = null,
        private array $extra = [],
    ) {
        self::assertOptionalStringList($this->allowedSchemes, 'allowedSchemes');
        self::assertExtra($this->extra, self::KNOWN_KEYS);
    }

    /**
     * @return list<string>|null
     */
    public function getAllowedSchemes(): ?array
    {
        return $this->allowedSchemes;
    }

    public function isFragmentAllowed(): ?bool
    {
        return self::toBool($this->allowFragment);
    }

    public function isValidUrlRequired(): ?bool
    {
        return self::toBool($this->requireValidUrl);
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
        return AttributeValidatorType::URI->value;
    }

    #[\Override]
    public function getKnownType(): AttributeValidatorType
    {
        return AttributeValidatorType::URI;
    }

    /**
     * @return array<string, mixed>
     */
    #[\Override]
    public function getConfig(): array
    {
        return self::encodeConfig(
            [
                'allowedSchemes' => $this->allowedSchemes,
                'allowFragment' => $this->allowFragment,
                'requireValidUrl' => $this->requireValidUrl,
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
            allowedSchemes: self::readStringList($config, 'allowedSchemes'),
            allowFragment: self::readBoolean($config, 'allowFragment'),
            requireValidUrl: self::readBoolean($config, 'requireValidUrl'),
            extra: self::readExtra($config, self::KNOWN_KEYS),
        );
    }
}
