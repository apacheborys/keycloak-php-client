<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile;

use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators\AttributeValidatorsDto;
use Assert\Assert;

readonly final class EnsureUserIdentifierAttributeDto
{
    /**
     * @param AttributeValidatorsDto|null $validators Validators to declare on the attribute.
     *        `null` (default) leaves validators entirely to whoever configures the realm.
     *        When given, the declared validators are written on create and reconciled on an
     *        attribute that already exists; validators of other types configured in Keycloak
     *        are kept.
     */
    public function __construct(
        private string $attributeName,
        private string $displayName,
        private bool $createIfMissing = false,
        private bool $exposeInJwt = false,
        private string $clientScopeName = 'profile',
        private ?string $jwtClaimName = null,
        private ?string $protocolMapperName = null,
        private ?AttributeValidatorsDto $validators = null,
    ) {
        Assert::that($this->attributeName)->string()->notBlank();
        Assert::that($this->displayName)->string()->notBlank();
        Assert::that($this->clientScopeName)->string()->notBlank();

        if ($this->jwtClaimName !== null) {
            Assert::that($this->jwtClaimName)->string()->notBlank();
        }

        if ($this->protocolMapperName !== null) {
            Assert::that($this->protocolMapperName)->string()->notBlank();
        }
    }

    public function getAttributeName(): string
    {
        return $this->attributeName;
    }

    public function getDisplayName(): string
    {
        return $this->displayName;
    }

    public function shouldCreateIfMissing(): bool
    {
        return $this->createIfMissing;
    }

    public function shouldExposeInJwt(): bool
    {
        return $this->exposeInJwt;
    }

    public function getClientScopeName(): string
    {
        return $this->clientScopeName;
    }

    public function getValidators(): ?AttributeValidatorsDto
    {
        return $this->validators;
    }

    public function hasDeclaredValidators(): bool
    {
        return $this->validators !== null;
    }

    public function getJwtClaimName(): string
    {
        if ($this->jwtClaimName !== null) {
            return $this->jwtClaimName;
        }

        return str_replace('-', '_', $this->attributeName);
    }

    public function getProtocolMapperName(): string
    {
        if ($this->protocolMapperName !== null) {
            return $this->protocolMapperName;
        }

        return $this->displayName . ' attribute';
    }
}
