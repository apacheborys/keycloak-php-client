<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile;

use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\AttributeDto;
use Apacheborys\KeycloakPhpClient\ValueObject\AttributeRequirement;
use Assert\Assert;

readonly final class UpdateUserProfileAttributeDto
{
    /**
     * @param AttributeRequirement|null $requirement Decides the attribute's `required` rule.
     *        `null` (default): a `null` rule on the attribute keeps the realm's rule, like every
     *        other `null` field. Give it to change the rule explicitly; `optional()` is the only way
     *        to remove a rule through an update.
     */
    public function __construct(
        private string $realm,
        private AttributeDto $attribute,
        private ?AttributeRequirement $requirement = null,
    ) {
        Assert::that($this->realm)->notEmpty();
    }

    public function getRealm(): string
    {
        return $this->realm;
    }

    public function getAttribute(): AttributeDto
    {
        return $this->attribute;
    }

    public function getRequirement(): ?AttributeRequirement
    {
        return $this->requirement;
    }
}
