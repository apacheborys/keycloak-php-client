<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Model;

use Assert\Assert;
use JsonSerializable;

final readonly class KeycloakUserAccess implements JsonSerializable
{
    public function __construct(
        private bool $manageGroupMembership,
        private bool $view,
        private bool $mapRoles,
        private bool $impersonate,
        private bool $manage,
    ) {
    }

    public function isManageGroupMembership(): bool
    {
        return $this->manageGroupMembership;
    }

    public function isView(): bool
    {
        return $this->view;
    }

    public function isMapRoles(): bool
    {
        return $this->mapRoles;
    }

    public function isImpersonate(): bool
    {
        return $this->impersonate;
    }

    public function isManage(): bool
    {
        return $this->manage;
    }

    /**
     * @return array<string, bool>
     */
    #[\Override]
    public function jsonSerialize(): array
    {
        return [
            'manageGroupMembership' => $this->manageGroupMembership,
            'view' => $this->view,
            'mapRoles' => $this->mapRoles,
            'impersonate' => $this->impersonate,
            'manage' => $this->manage,
        ];
    }

    /**
     * Keycloak 26.0 sends all five flags; 26.8 sends only the granted ones. A missing flag is not granted.
     *
     * @param array<mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $flag = static function (string $key) use ($data): bool {
            if (!array_key_exists($key, $data)) {
                return false;
            }

            Assert::that($data[$key])->boolean();

            return $data[$key];
        };

        return new self(
            manageGroupMembership: $flag('manageGroupMembership'),
            view: $flag('view'),
            mapRoles: $flag('mapRoles'),
            impersonate: $flag('impersonate'),
            manage: $flag('manage'),
        );
    }
}
