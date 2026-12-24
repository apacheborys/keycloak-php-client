<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Service;

use Apacheborys\KeycloakPhpClient\DTO\Request\ClientScope\CreateClientScopeProtocolMapperDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\CreateUserProfileAttributeDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\EnsureUserIdentifierAttributeDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\ClientScope\GetClientScopeProtocolMappersDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\ClientScope\GetClientScopesDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\GetUserProfileDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\ClientScope\UpdateClientScopeProtocolMapperDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\UpdateUserProfileAttributeDto;
use Apacheborys\KeycloakPhpClient\DTO\Response\Realm\ClientScopeDto;
use Apacheborys\KeycloakPhpClient\DTO\Response\Realm\ClientScopesProtocolMapperDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\AttributeDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\AttributeRequiredDto;
use Apacheborys\KeycloakPhpClient\Http\KeycloakHttpClientInterface;
use Apacheborys\KeycloakPhpClient\ValueObject\AttributePermission;
use LogicException;
use Override;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\UuidInterface;

final readonly class KeycloakUserIdentifierAttributeService implements KeycloakUserIdentifierAttributeServiceInterface
{
    public function __construct(
        private KeycloakHttpClientInterface $httpClient,
        private ?LoggerInterface $logger = null,
    ) {
    }

    #[Override]
    public function ensureUserIdentifierAttribute(
        string $realm,
        EnsureUserIdentifierAttributeDto $dto
    ): void {
        $profile = $this->httpClient->getUserProfile(
            dto: new GetUserProfileDto(realm: $realm),
        );

        if (!$profile->hasAttribute(attributeName: $dto->getAttributeName())) {
            if (!$dto->shouldCreateIfMissing()) {
                $this->debug(
                    message: 'User identifier attribute is missing and auto-create is disabled.',
                    context: [
                        'realm' => $realm,
                        'attribute_name' => $dto->getAttributeName(),
                    ],
                );

                throw new LogicException(
                    message: sprintf(
                        'User profile attribute "%s" is missing in realm "%s".',
                        $dto->getAttributeName(),
                        $realm,
                    )
                );
            }

            $this->httpClient->createUserProfileAttribute(
                dto: new CreateUserProfileAttributeDto(
                    realm: $realm,
                    attribute: $this->buildIdentifierAttribute(dto: $dto),
                ),
            );
            $this->debug(
                message: 'User identifier attribute was created in user profile.',
                context: [
                    'realm' => $realm,
                    'attribute_name' => $dto->getAttributeName(),
                    'validators' => array_keys($dto->getValidators()?->toKeycloakArray() ?? []),
                ],
            );
        } else {
            $this->reconcileAttribute(
                realm: $realm,
                dto: $dto,
                attribute: $profile->getAttribute(attributeName: $dto->getAttributeName()),
            );
        }

        if (!$dto->shouldExposeInJwt()) {
            return;
        }

        $clientScope = $this->resolveClientScopeByName(
            realm: $realm,
            clientScopeName: $dto->getClientScopeName(),
        );
        $clientScopeId = $clientScope->getId();
        if (!$clientScopeId instanceof UuidInterface) {
            throw new LogicException(
                message: sprintf(
                    'Client scope "%s" in realm "%s" does not have identifier.',
                    $clientScope->getName(),
                    $realm,
                )
            );
        }

        $protocolMappers = $this->httpClient->getClientScopeProtocolMappers(
            dto: new GetClientScopeProtocolMappersDto(
                realm: $realm,
                clientScopeId: $clientScopeId,
            ),
        );
        $existingMapper = $this->findUserAttributeMapper(
            protocolMappers: $protocolMappers,
            attributeName: $dto->getAttributeName(),
        );

        $protocolMapperPayload = $this->buildProtocolMapperPayload(
            dto: $dto,
            existingMapper: $existingMapper,
        );

        if ($existingMapper?->getId() instanceof UuidInterface) {
            $this->httpClient->updateClientScopeProtocolMapper(
                dto: new UpdateClientScopeProtocolMapperDto(
                    realm: $realm,
                    clientScopeId: $clientScopeId,
                    protocolMapperId: $existingMapper->getId(),
                    protocolMapper: $protocolMapperPayload,
                ),
            );
            $this->debug(
                message: 'User identifier protocol mapper was updated.',
                context: [
                    'realm' => $realm,
                    'client_scope' => $clientScope->getName(),
                    'attribute_name' => $dto->getAttributeName(),
                ],
            );

            return;
        }

        $this->httpClient->createClientScopeProtocolMapper(
            dto: new CreateClientScopeProtocolMapperDto(
                realm: $realm,
                clientScopeId: $clientScopeId,
                protocolMapper: $protocolMapperPayload,
            ),
        );
        $this->debug(
            message: 'User identifier protocol mapper was created.',
            context: [
                'realm' => $realm,
                'client_scope' => $clientScope->getName(),
                'attribute_name' => $dto->getAttributeName(),
            ],
        );
    }

    private function buildIdentifierAttribute(EnsureUserIdentifierAttributeDto $dto): AttributeDto
    {
        return new AttributeDto(
            name: $dto->getAttributeName(),
            displayName: $dto->getDisplayName(),
            permissions: [
                'view' => [AttributePermission::ADMIN->value, AttributePermission::USER->value],
                'edit' => [AttributePermission::ADMIN->value],
            ],
            multivalued: false,
            required: $dto->getRequirement()?->getRule(),
            annotations: [
                'inputType' => 'text',
            ],
            validators: $dto->getValidators(),
        );
    }

    /**
     * Brings an attribute that already exists in line with what the application needs, in one write.
     *
     * Validators configured in Keycloak for types the caller did not declare are left untouched:
     * the realm, not the application, owns everything the application does not ask for. The one
     * exception is the edit permission: the attribute decides which local user a token belongs to,
     * so users must never be able to edit it and administrators always must, whatever the realm
     * says. When nothing has to change,
     * nothing is written, so calling ensureUserIdentifierAttribute() repeatedly stays read-only.
     */
    private function reconcileAttribute(
        string $realm,
        EnsureUserIdentifierAttributeDto $dto,
        ?AttributeDto $attribute,
    ): void {
        if ($attribute === null) {
            return;
        }

        $updated = $attribute;
        $changedFields = [];

        $declared = $dto->getValidators();
        if ($declared !== null) {
            foreach ($declared->getValidators() as $validator) {
                $updated = $updated->withValidator(validator: $validator);
            }

            if ($updated->getValidations() !== $attribute->getValidations()) {
                $changedFields[] = 'validations';
            }
        }

        $requirement = $dto->getRequirement();
        if ($requirement !== null && !self::sameRule($attribute->getRequired(), $requirement->getRule())) {
            $updated = $updated->withRequired(required: $requirement->getRule());
            $changedFields[] = 'required';
        }

        $permissions = $updated->getPermissions();
        $editors = self::safeEditors(editors: $permissions['edit']);
        if ($editors !== $permissions['edit']) {
            $updated = $updated->withPermissions(permissions: [
                'view' => $permissions['view'],
                'edit' => $editors,
            ]);
            $changedFields[] = 'permissions.edit';
        }

        if ($changedFields === []) {
            return;
        }

        $this->httpClient->updateUserProfileAttribute(
            dto: new UpdateUserProfileAttributeDto(
                realm: $realm,
                attribute: $updated,
                requirement: $requirement,
            ),
        );
        $this->debug(
            message: 'User identifier attribute was reconciled.',
            context: [
                'realm' => $realm,
                'attribute_name' => $dto->getAttributeName(),
                'changed_fields' => $changedFields,
                'validators' => array_keys($updated->getValidations()),
            ],
        );
    }

    /**
     * Whether two rules require the same thing. Unknown fields the realm added are not compared:
     * the update keeps them, so they never call for a write.
     */
    private static function sameRule(?AttributeRequiredDto $current, ?AttributeRequiredDto $declared): bool
    {
        if ($current === null || $declared === null) {
            return $current === $declared;
        }

        return $current->getRoles() === $declared->getRoles() && $current->getScopes() === $declared->getScopes();
    }

    /**
     * Users must never edit the identifier attribute, and administrators must always be able to:
     * the application writes it through the admin API. Other entries the realm added are kept.
     *
     * @param list<string> $editors
     * @return list<string>
     */
    private static function safeEditors(array $editors): array
    {
        $safe = array_values(array_filter(
            $editors,
            static fn (string $role): bool => $role !== AttributePermission::USER->value,
        ));
        if (!in_array(AttributePermission::ADMIN->value, $safe, true)) {
            array_unshift($safe, AttributePermission::ADMIN->value);
        }

        return $safe;
    }

    private function resolveClientScopeByName(string $realm, string $clientScopeName): ClientScopeDto
    {
        $clientScopes = $this->httpClient->getClientScopes(
            dto: new GetClientScopesDto(realm: $realm),
        );

        foreach ($clientScopes as $clientScope) {
            if ($clientScope->getName() === $clientScopeName) {
                return $clientScope;
            }
        }

        throw new LogicException(
            message: sprintf(
                'Client scope "%s" was not found in realm "%s".',
                $clientScopeName,
                $realm,
            )
        );
    }

    /**
     * @param list<ClientScopesProtocolMapperDto> $protocolMappers
     */
    private function findUserAttributeMapper(
        array $protocolMappers,
        string $attributeName
    ): ?ClientScopesProtocolMapperDto {
        foreach ($protocolMappers as $mapper) {
            if ($mapper->getProtocolMapper() !== 'oidc-usermodel-attribute-mapper') {
                continue;
            }

            $configuredAttributeName = $mapper->getConfig()->get('user.attribute');
            if ($configuredAttributeName !== $attributeName) {
                continue;
            }

            return $mapper;
        }

        return null;
    }

    private function buildProtocolMapperPayload(
        EnsureUserIdentifierAttributeDto $dto,
        ?ClientScopesProtocolMapperDto $existingMapper
    ): ClientScopesProtocolMapperDto {
        return new ClientScopesProtocolMapperDto(
            id: $existingMapper?->getId(),
            name: $existingMapper?->getName() ?? $dto->getProtocolMapperName(),
            protocol: 'openid-connect',
            protocolMapper: 'oidc-usermodel-attribute-mapper',
            consentRequired: $existingMapper?->isConsentRequired() ?? false,
            config: $this->buildProtocolMapperConfig(dto: $dto),
        );
    }

    /**
     * @return array<string, string>
     */
    private function buildProtocolMapperConfig(EnsureUserIdentifierAttributeDto $dto): array
    {
        return [
            'claim.name' => $dto->getJwtClaimName(),
            'jsonType.label' => 'String',
            'id.token.claim' => 'true',
            'access.token.claim' => 'true',
            'userinfo.token.claim' => 'true',
            'introspection.token.claim' => 'true',
            'lightweight.claim' => 'false',
            'user.attribute' => $dto->getAttributeName(),
            'multivalued' => 'false',
            'aggregate.attrs' => 'false',
        ];
    }

    /**
     * @param array<string, mixed> $context
     */
    private function debug(string $message, array $context = []): void
    {
        $this->logger?->debug(message: $message, context: $context);
    }
}
