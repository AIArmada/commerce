<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Features\AddressLifecycle\Api;

use AIArmada\Addressing\Features\AddressLifecycle\Models\Address;
use AIArmada\Addressing\Features\AddressLifecycle\Models\Addressable;
use AIArmada\Addressing\Features\AddressLifecycle\Models\AddressSnapshot;

interface AddressAdminApi
{
    public const ADDRESS_MODEL = Address::class;

    public const ADDRESSABLE_MODEL = Addressable::class;

    public const SNAPSHOT_MODEL = AddressSnapshot::class;

    /** @return array<string, string> */
    public function assignmentIdsByRole(string $addressId): array;

    /** @return array{country: ?string, state: ?string, city: ?string} */
    public function canonicalNames(string $addressId): array;

    /** @return list<array{role: string, area_name: ?string, area_type: ?string, is_primary: bool}> */
    public function areaAssignments(string $addressId): array;

    public function addressLabel(string $addressId): ?string;
}
