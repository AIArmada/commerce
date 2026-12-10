<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Features\AddressLifecycle\Queries;

use AIArmada\Addressing\Features\AddressLifecycle\Api\AddressAdminApi;
use AIArmada\Addressing\Features\AddressLifecycle\Models\Address;
use AIArmada\Addressing\Features\AddressLifecycle\Models\Addressable;
use AIArmada\Addressing\Features\AddressLifecycle\Models\AddressSnapshot;
use Illuminate\Database\Eloquent\Model;

final readonly class EloquentAddressAdminApi implements AddressAdminApi
{
    /** @return class-string<Model> */
    public function addressModelClass(): string
    {
        return Address::class;
    }

    /** @return class-string<Model> */
    public function addressableModelClass(): string
    {
        return Addressable::class;
    }

    /** @return class-string<Model> */
    public function snapshotModelClass(): string
    {
        return AddressSnapshot::class;
    }

    public function addressOwnerScopeConfig(): array
    {
        $config = Address::ownerScopeConfig();

        return [
            'enabled' => $config->enabled,
            'includeGlobal' => $config->includeGlobal,
            'ownerTypeColumn' => $config->ownerTypeColumn,
            'ownerIdColumn' => $config->ownerIdColumn,
        ];
    }

    public function addressableOwnerScopeConfig(): array
    {
        $config = Addressable::ownerScopeConfig();

        return [
            'enabled' => $config->enabled,
            'includeGlobal' => $config->includeGlobal,
            'ownerTypeColumn' => $config->ownerTypeColumn,
            'ownerIdColumn' => $config->ownerIdColumn,
        ];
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
            'country' => self::nullableString($address->country()->first()?->getAttribute('name')),
            'state' => self::nullableString($address->state()->first()?->getAttribute('name')),
            'city' => self::nullableString($address->city()->first()?->getAttribute('name')),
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
                'area_name' => self::nullableString($assignment->area?->getAttribute('name')),
                'area_type' => self::nullableString($assignment->area?->getAttribute('type')),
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

    private static function nullableString(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }
}
