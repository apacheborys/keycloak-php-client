<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators;

interface AttributeValidatorInterface
{
    public function getType(): string;

    /**
     * The matching enum case, or null for a validator type this library does not model
     * (a custom validator provider, or one added by a newer Keycloak).
     */
    public function getKnownType(): ?AttributeValidatorType;

    /**
     * Configuration exactly as Keycloak stores it under `validations.<type>`.
     *
     * @return array<string, mixed>
     */
    public function getConfig(): array;

    /**
     * @return array{type: string, config: array<string, mixed>}
     */
    public function toArray(): array;
}
