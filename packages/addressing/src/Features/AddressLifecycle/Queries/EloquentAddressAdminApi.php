<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Features\AddressLifecycle\Queries;

use AIArmada\Addressing\Features\AddressLifecycle\Api\AddressAdminApi;
use AIArmada\Addressing\Features\AddressLifecycle\Models\Address;
use AIArmada\Addressing\Features\AddressLifecycle\Models\Addressable;
use AIArmada\Addressing\Features\AddressLifecycle\Models\AddressSnapshot;

final readonly class EloquentAddressAdminApi implements AddressAdminApi
{
    public function addressModelClass(): string
    {
        return Address::class;
    }

    public function addressableModelClass(): string
    {
        return Addressable::class;
    }

    public function snapshotModelClass(): string
    {
        return AddressSnapshot::class;
    }

    public function assignmentIdsByRole(string $addressId): array
    {
        $address = Address::query()->find($addressId);

        if ($address === null) {
            return [];
        }

        return $address->areaAssignments()->pluck('address_area_id', 'role')->toArray();
    }

    public function canonicalNames(string $addressId): array
    {
        $address = Address::query()->find($addressId);

        if ($address === null) {
            return ['country' => null, 'state' => null, 'city' => null];
        }

        return [
            'country' => $address->country()->first()?->name,
            'state' => $address->state()->first()?->name,
            'city' => $address->city()->first()?->name,
        ];
    }

    public function areaAssignments(string $addressId): array
    {
        $address = Address::query()->find($addressId);

        if ($address === null) {
            return [];
        }

        return array_values($address->areaAssignments()
            ->with('area')
            ->orderBy('role')
            ->orderBy('address_area_id')
            ->get()
            ->map(static fn ($assignment): array => [
                'role' => (string) $assignment->getAttribute('role'),
                'area_name' => $assignment->area?->name !== null ? (string) $assignment->area->name : null,
                'area_type' => $assignment->area?->type !== null ? (string) $assignment->area->type : null,
                'is_primary' => (bool) $assignment->getAttribute('is_primary'),
            ])
            ->all());
    }

    public function addressLabel(string $addressId): ?string
    {
        $address = Address::query()->find($addressId);

        if ($address === null) {
            return null;
        }

        $label = $address->formatted_address ?: $address->line1;

        return is_string($label) && $label !== '' ? $label : null;
    }
}
