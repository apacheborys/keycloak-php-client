<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Http\Internal;

use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\UserProfileDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\CreateUserProfileAttributeDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\CreateUserProfileGroupDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\DeleteUserProfileAttributeDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\DeleteUserProfileGroupDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\GetUserProfileDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\UpdateUserProfileAttributeDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\UpdateUserProfileGroupDto;
use Apacheborys\KeycloakPhpClient\Http\UserProfileManagementHttpClientInterface;
use Apacheborys\KeycloakPhpClient\Token\AccessTokenProviderInterface;
use RuntimeException;

/** @internal not part of the public API */
final readonly class UserProfileManagementHttpClient implements UserProfileManagementHttpClientInterface
{
    public function __construct(
        private KeycloakHttpCore $httpCore,
        private AccessTokenProviderInterface $accessTokenProvider,
    ) {}

    #[\Override]
    public function getUserProfile(GetUserProfileDto $dto): UserProfileDto
    {
        return $this->fetchUserProfile(realm: $dto->getRealm());
    }

    #[\Override]
    public function createUserProfileAttribute(CreateUserProfileAttributeDto $dto): UserProfileDto
    {
        $profile = $this->fetchUserProfile(realm: $dto->getRealm());
        $attributeName = $dto->getAttribute()->getName();
        if ($profile->hasAttribute(attributeName: $attributeName)) {
            throw new RuntimeException(
                sprintf('User profile attribute "%s" already exists in realm "%s".', $attributeName, $dto->getRealm()),
            );
        }

        return $this->saveUserProfile(
            realm: $dto->getRealm(),
            profile: $profile->withAppendedAttribute(attribute: $dto->getAttribute()),
        );
    }

    #[\Override]
    public function updateUserProfileAttribute(UpdateUserProfileAttributeDto $dto): UserProfileDto
    {
        $profile = $this->fetchUserProfile(realm: $dto->getRealm());
        $attributeName = $dto->getAttribute()->getName();
        if (!$profile->hasAttribute(attributeName: $attributeName)) {
            throw new RuntimeException(
                sprintf('User profile attribute "%s" was not found in realm "%s".', $attributeName, $dto->getRealm()),
            );
        }

        return $this->saveUserProfile(
            realm: $dto->getRealm(),
            profile: $profile->withUpdatedAttribute(
                attribute: $dto->getAttribute(),
                requirement: $dto->getRequirement(),
            ),
        );
    }

    #[\Override]
    public function deleteUserProfileAttribute(DeleteUserProfileAttributeDto $dto): UserProfileDto
    {
        $profile = $this->fetchUserProfile(realm: $dto->getRealm());
        if (!$profile->hasAttribute(attributeName: $dto->getAttributeName())) {
            throw new RuntimeException(
                sprintf(
                    'User profile attribute "%s" was not found in realm "%s".',
                    $dto->getAttributeName(),
                    $dto->getRealm(),
                ),
            );
        }

        return $this->saveUserProfile(
            realm: $dto->getRealm(),
            profile: $profile->withoutAttribute(attributeName: $dto->getAttributeName()),
        );
    }

    #[\Override]
    public function createUserProfileGroup(CreateUserProfileGroupDto $dto): UserProfileDto
    {
        $profile = $this->fetchUserProfile(realm: $dto->getRealm());
        $groupName = $dto->getGroup()->getName();
        if ($profile->hasGroup(groupName: $groupName)) {
            throw new RuntimeException(
                sprintf('User profile group "%s" already exists in realm "%s".', $groupName, $dto->getRealm()),
            );
        }

        return $this->saveUserProfile(
            realm: $dto->getRealm(),
            profile: $profile->withAppendedGroup(group: $dto->getGroup()),
        );
    }

    #[\Override]
    public function updateUserProfileGroup(UpdateUserProfileGroupDto $dto): UserProfileDto
    {
        $profile = $this->fetchUserProfile(realm: $dto->getRealm());
        $groupName = $dto->getGroup()->getName();
        if (!$profile->hasGroup(groupName: $groupName)) {
            throw new RuntimeException(
                sprintf('User profile group "%s" was not found in realm "%s".', $groupName, $dto->getRealm()),
            );
        }

        return $this->saveUserProfile(
            realm: $dto->getRealm(),
            profile: $profile->withUpdatedGroup(group: $dto->getGroup()),
        );
    }

    #[\Override]
    public function deleteUserProfileGroup(DeleteUserProfileGroupDto $dto): UserProfileDto
    {
        $profile = $this->fetchUserProfile(realm: $dto->getRealm());
        if (!$profile->hasGroup(groupName: $dto->getGroupName())) {
            throw new RuntimeException(
                sprintf(
                    'User profile group "%s" was not found in realm "%s".',
                    $dto->getGroupName(),
                    $dto->getRealm(),
                ),
            );
        }

        return $this->saveUserProfile(
            realm: $dto->getRealm(),
            profile: $profile->withoutGroup(groupName: $dto->getGroupName()),
        );
    }

    private function fetchUserProfile(string $realm): UserProfileDto
    {
        $token = $this->accessTokenProvider->getAccessToken();
        $endpoint = $this->httpCore->buildEndpoint(path: '/admin/realms/' . $realm . '/users/profile');
        $request = $this->httpCore->createRequest(
            method: 'GET',
            endpoint: $endpoint,
            headers: [
                'Authorization' => 'Bearer ' . $token->getRawToken(),
                'Accept' => 'application/json',
            ],
        );

        $response = $this->httpCore->sendRequest(request: $request);
        return $this->httpCore->mapJsonObjectResponse(
            request: $request,
            response: $response,
            mapper: static fn(array $data): UserProfileDto => UserProfileDto::fromArray(data: $data),
        );
    }

    private function saveUserProfile(string $realm, UserProfileDto $profile): UserProfileDto
    {
        $token = $this->accessTokenProvider->getAccessToken();
        $endpoint = $this->httpCore->buildEndpoint(path: '/admin/realms/' . $realm . '/users/profile');

        $payload = $profile->toKeycloakJson();

        $request = $this->httpCore->createRequest(
            method: 'PUT',
            endpoint: $endpoint,
            headers: [
                'Authorization' => 'Bearer ' . $token->getRawToken(),
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ],
            body: $payload,
        );

        $response = $this->httpCore->sendRequest(request: $request);
        $body = (string) $response->getBody();

        if ($body === '') {
            $this->httpCore->assertSuccessfulResponse(
                request: $request,
                response: $response,
            );

            return $profile;
        }

        return $this->httpCore->mapJsonObjectResponse(
            request: $request,
            response: $response,
            mapper: static fn(array $data): UserProfileDto => UserProfileDto::fromArray(data: $data),
        );
    }
}
