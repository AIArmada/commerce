<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Features\AddressLifecycle\Api;

interface AddressAdminApi
{
    public function addressModelClass(): string;

    public function addressableModelClass(): string;

    public function snapshotModelClass(): string;

    /** @return array<string, string> */
    public function assignmentIdsByRole(string $addressId): array;

    /** @return array{country: ?string, state: ?string, city: ?string} */
    public function canonicalNames(string $addressId): array;

    /** @return list<array{role: string, area_name: ?string, area_type: ?string, is_primary: bool}> */
    public function areaAssignments(string $addressId): array;

    public function addressLabel(string $addressId): ?string;
}
