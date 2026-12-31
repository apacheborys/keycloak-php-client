<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Http;

use Apacheborys\KeycloakPhpClient\DTO\Request\User\CreateUserDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\DeleteUserDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\GetUserByIdDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\GetUserCredentialsDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\ResetUserPasswordDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\SearchUsersDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\SetUserPasswordDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\UpdateUserDto;
use Apacheborys\KeycloakPhpClient\Entity\KeycloakUser;
use Apacheborys\KeycloakPhpClient\Entity\KeycloakUserCredential;
use Ramsey\Uuid\UuidInterface;

interface UserManagementHttpClientInterface
{
    /**
     * @return list<KeycloakUser>
     */
    public function getUsers(SearchUsersDto $dto): array;

    public function getUserById(GetUserByIdDto $dto): KeycloakUser;

    /**
     * Supports custom user attributes through CreateUserDto profile payload.
     */
    /**
     * @return ?UuidInterface the new user's id, from the Location header; null when Keycloak sent none
     */
    public function createUser(CreateUserDto $dto): ?UuidInterface;

    /**
     * Supports full user attribute updates through UpdateUserDto profile payload.
     * HTTP calls require UpdateUserDto::getUserId() to be non-null; the service layer
     * resolves it for mapper-generated DTOs before calling transport.
     */
    public function updateUser(UpdateUserDto $dto): void;

    /**
     * HTTP calls require DeleteUserDto::getUserId() to be non-null; the service layer
     * resolves it for mapper-generated DTOs before calling transport.
     */
    public function deleteUser(DeleteUserDto $dto): void;

    /**
     * @param array<mixed> $payload
     * @return array<mixed>
     */
    public function createRealm(array $payload): array;

    public function resetPassword(ResetUserPasswordDto $dto): void;

    /**
     * Sets a password by Keycloak id, without reading the user first (TDD-010 §4.4).
     */
    public function setPassword(SetUserPasswordDto $dto): void;

    /**
     * The user's credentials, without secrets (TDD-010 §4.5).
     *
     * @return list<KeycloakUserCredential>
     */
    public function getUserCredentials(GetUserCredentialsDto $dto): array;
}
