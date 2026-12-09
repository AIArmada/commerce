<?php

declare(strict_types=1);

namespace AIArmada\Events\Integrations\Authz;

use AIArmada\Authz\Features\Authorization\Api\RoleAdministrationApi;
use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\Events\Contracts\AuthzPort;

final class AuthzPortAdapter implements AuthzPort
{
    public function available(): bool
    {
        return interface_exists(RoleAdministrationApi::class) && (bool) config('authz.scopes.enabled', false);
    }

    public function resolveRecordScope(string $recordType, string $recordId): string | int | null
    {
        return app(RoleAdministrationApi::class)->resolveRecordScope(new RecordReference($recordType, $recordId));
    }

    public function assignExistingRole(string $recordType, string $recordId, string $roleName, string $guard, string | int $scopeId): bool
    {
        return app(RoleAdministrationApi::class)->assignExistingRole(
            new RecordReference($recordType, $recordId),
            $roleName,
            $guard,
            $scopeId,
        );
    }
}
