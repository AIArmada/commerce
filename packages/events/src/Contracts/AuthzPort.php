<?php

declare(strict_types=1);

namespace AIArmada\Events\Contracts;

interface AuthzPort
{
    public function available(): bool;

    public function resolveRecordScope(string $recordType, string $recordId): string | int | null;

    public function assignExistingRole(string $recordType, string $recordId, string $roleName, string $guard, string | int $scopeId): bool;
}
