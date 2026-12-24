<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\ValueObject;

use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\AttributeRequiredDto;

/**
 * Whether a declared user-profile attribute must be filled in. Keycloak treats a missing value of a
 * required attribute as an unfinished profile and blocks the login, so "optional" is a decision of
 * its own and not the absence of one. Not declaring a requirement at all (null where this type is
 * accepted) leaves the realm's current setting alone.
 */
final readonly class AttributeRequirement
{
    private function __construct(private ?AttributeRequiredDto $rule)
    {
    }

    public static function optional(): self
    {
        return new self(rule: null);
    }

    /**
     * An empty rule (no roles, no scopes) means "always required".
     */
    public static function required(AttributeRequiredDto $rule): self
    {
        return new self(rule: $rule);
    }

    /**
     * The rule to store in the attribute's `required` field; null for an optional attribute.
     */
    public function getRule(): ?AttributeRequiredDto
    {
        return $this->rule;
    }
}
