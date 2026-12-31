<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Service;

use Apacheborys\KeycloakPhpClient\DTO\PasswordDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\SearchUsersDto;
use Apacheborys\KeycloakPhpClient\Entity\KeycloakUser;
use Apacheborys\KeycloakPhpClient\Entity\KeycloakUserInterface;
use Apacheborys\KeycloakPhpClient\ValueObject\KeycloakRequiredAction;
use Ramsey\Uuid\UuidInterface;

interface KeycloakUserManagementServiceInterface
{
    public function createUser(KeycloakUserInterface $localUser, PasswordDto $passwordDto): KeycloakUser;

    /**
     * Creates the user with no credential and the given required actions: the user sets a password at the first
     * login (keycloak-cluster TDD-010 §4.3, for a hash that cannot be exported). Never a random secret.
     *
     * @param list<KeycloakRequiredAction>|null $requiredActions null: UPDATE_PASSWORD
     */
    public function createUserWithoutPassword(
        KeycloakUserInterface $localUser,
        ?array $requiredActions = null,
    ): KeycloakUser;

    /**
     * @return list<KeycloakUser>
     */
    public function searchUsers(SearchUsersDto $dto): array;

    public function findUser(KeycloakUserInterface $localUser): KeycloakUser;

    /**
     * The Keycloak users holding the local user's id attribute, whatever its Keycloak id says: none, one, or two
     * when the attribute is not unique (the search stops at two). keycloak-cluster ADR 0019: one is a link, two a
     * conflict.
     *
     * @return list<KeycloakUser>
     */
    public function findUsersByLocalId(KeycloakUserInterface $localUser): array;

    public function findUserById(string $realm, UuidInterface $userId): KeycloakUser;

    public function updateUser(
        KeycloakUserInterface $oldUserVersion,
        KeycloakUserInterface $newUserVersion,
    ): KeycloakUser;

    public function deleteUser(KeycloakUserInterface $user): void;
}
