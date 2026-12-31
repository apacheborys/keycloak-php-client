<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\DTO\Request\User;

use Apacheborys\KeycloakPhpClient\Model\KeycloakCredential;
use Apacheborys\KeycloakPhpClient\ValueObject\KeycloakRequiredAction;

final readonly class CreateUserDto
{
    public function __construct(
        private CreateUserProfileDto $profile,
        /**
         * @var list<KeycloakCredential>
         */
        private array $credentials = [],
        /**
         * Actions the user must take at the first login, such as UPDATE_PASSWORD (keycloak-cluster TDD-010 §4.3).
         *
         * @var list<KeycloakRequiredAction>
         */
        private array $requiredActions = [],
    ) {}

    public function getProfile(): CreateUserProfileDto
    {
        return $this->profile;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $result = $this->profile->toArray();

        if ($this->credentials !== []) {
            $result['credentials'] = array_map(
                callback: static fn(KeycloakCredential $credentials): array => $credentials->jsonSerialize(),
                array: $this->credentials,
            );
        }

        if ($this->requiredActions !== []) {
            $result['requiredActions'] = array_map(
                callback: static fn(KeycloakRequiredAction $action): string => $action->value(),
                array: $this->requiredActions,
            );
        }

        return $result;
    }
}
