<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Features\AddressLifecycle\Api;

interface AddressAdminApi
{
    /** @return class-string */
    public function addressModelClass(): string;

    /** @return class-string */
    public function addressableModelClass(): string;

    /** @return class-string */
    public function snapshotModelClass(): string;

    /** @return array{enabled: bool, includeGlobal: bool, ownerTypeColumn: string, ownerIdColumn: string} */
    public function addressOwnerScopeConfig(): array;

    /** @return array{enabled: bool, includeGlobal: bool, ownerTypeColumn: string, ownerIdColumn: string} */
    public function addressableOwnerScopeConfig(): array;

    /** @return array<string, string> */
    public function assignmentIdsByRole(string $addressId): array;

    /** @return array{country: ?string, state: ?string, city: ?string} */
    public function canonicalNames(string $addressId): array;

    /** @return list<array{role: string, area_name: ?string, area_type: ?string, is_primary: bool}> */
    public function areaAssignments(string $addressId): array;

    public function addressLabel(string $addressId): ?string;
}
