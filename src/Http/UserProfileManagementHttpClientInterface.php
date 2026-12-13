<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Http;

use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\UserProfileDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\CreateUserProfileAttributeDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\CreateUserProfileGroupDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\DeleteUserProfileAttributeDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\DeleteUserProfileGroupDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\GetUserProfileDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\UpdateUserProfileAttributeDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\UpdateUserProfileGroupDto;

/**
 * Realm Settings -> User profile: the realm's user-profile schema.
 *
 * This is the attribute and group configuration an administrator edits on the **Attributes** and
 * **Attribute groups** tabs, not the users themselves - those belong to
 * {@see UserManagementHttpClientInterface}.
 *
 * Keycloak stores the whole schema as one document, so every operation here reads it, changes the
 * one element addressed by the DTO and writes the document back, leaving everything else - including
 * fields this library does not model - untouched. Each call returns the resulting document.
 */
interface UserProfileManagementHttpClientInterface
{
    public function getUserProfile(GetUserProfileDto $dto): UserProfileDto;

    public function createUserProfileAttribute(CreateUserProfileAttributeDto $dto): UserProfileDto;

    public function updateUserProfileAttribute(UpdateUserProfileAttributeDto $dto): UserProfileDto;

    public function deleteUserProfileAttribute(DeleteUserProfileAttributeDto $dto): UserProfileDto;

    public function createUserProfileGroup(CreateUserProfileGroupDto $dto): UserProfileDto;

    public function updateUserProfileGroup(UpdateUserProfileGroupDto $dto): UserProfileDto;

    /**
     * Keycloak rejects deleting a group while an attribute still declares it.
     */
    public function deleteUserProfileGroup(DeleteUserProfileGroupDto $dto): UserProfileDto;
}
