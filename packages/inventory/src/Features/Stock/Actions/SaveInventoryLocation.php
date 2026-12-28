<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Stock\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Inventory\Enums\TemperatureZone;
use AIArmada\Inventory\Features\Stock\Models\InventoryLocation;
use AIArmada\Inventory\Support\InventoryOwnerScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final readonly class SaveInventoryLocation
{
    public function getOrCreateDefault(): InventoryLocation
    {
        if (InventoryOwnerScope::isEnabled()) {
            OwnerContext::assertResolvedOrExplicitGlobal(
                InventoryOwnerScope::resolveOwner(),
                'Default location creation requires an owner context or explicit global context.',
            );
        }

        $query = $this->ownedQuery()->where('code', InventoryLocation::DEFAULT_LOCATION_CODE);
        $existing = (clone $query)->first();

        if ($existing !== null) {
            return $existing;
        }

        try {
            return $this->create([
                'code' => InventoryLocation::DEFAULT_LOCATION_CODE,
                'name' => 'Default Location',
                'is_active' => true,
                'priority' => 100,
            ]);
        } catch (UniqueConstraintViolationException $exception) {
            return $query->first() ?? throw $exception;
        }
    }

    /** @param array<string, mixed> $attributes */
    public function create(array $attributes): InventoryLocation
    {
        return DB::transaction(function () use ($attributes): InventoryLocation {
            $query = $this->ownedQuery();
            $parent = $this->assertParent($query, $attributes);
            $zone = $attributes['temperature_zone'] ?? null;
            $this->assertTemperatureCompatible($parent, is_string($zone) ? $zone : null);

            $location = new InventoryLocation($this->editable($attributes));

            if (InventoryOwnerScope::isEnabled()) {
                $owner = InventoryOwnerScope::resolveOwner();
                $location->owner_type = $owner?->getMorphClass();
                $location->owner_id = $owner?->getKey();
            }

            $location->save();

            return $location;
        });
    }

    /** @param array<string, mixed> $attributes */
    public function update(InventoryLocation $location, array $attributes): InventoryLocation
    {
        return DB::transaction(function () use ($location, $attributes): InventoryLocation {
            $query = $this->ownedQuery();

            if (array_key_exists('parent_id', $attributes)) {
                (clone $query)->orderBy('id')->lockForUpdate()->pluck('id');
            }

            $locked = (clone $query)->whereKey($location->getKey())->lockForUpdate()->firstOrFail();
            $parentId = array_key_exists('parent_id', $attributes) ? $attributes['parent_id'] : $locked->parent_id;
            $parent = null;

            if ($parentId !== null) {
                $parent = (clone $query)->whereKey($parentId)->lockForUpdate()->firstOrFail();
            }

            $zone = array_key_exists('temperature_zone', $attributes)
                ? $attributes['temperature_zone']
                : $locked->temperature_zone;
            $this->assertTemperatureCompatible($parent, is_string($zone) ? $zone : null);

            $locked->update($this->editable($attributes));

            return $locked;
        }, 3);
    }

    public function delete(InventoryLocation $location): bool
    {
        return DB::transaction(function () use ($location): bool {
            $query = $this->ownedQuery();
            (clone $query)->orderBy('id')->lockForUpdate()->pluck('id');
            $locked = $query->whereKey($location->getKey())->firstOrFail();

            return (bool) $locked->delete();
        }, 3);
    }

    /** @return Builder<InventoryLocation> */
    private function ownedQuery(): Builder
    {
        $query = InventoryLocation::query();

        if (InventoryOwnerScope::isEnabled()) {
            $owner = InventoryOwnerScope::resolveOwner();
            OwnerContext::assertResolvedOrExplicitGlobal($owner);
            $query->forOwner($owner, false);
        }

        return $query;
    }

    /** @param Builder<InventoryLocation> $query
     * @param  array<string, mixed>  $attributes
     */
    private function assertParent(Builder $query, array $attributes): ?InventoryLocation
    {
        if (! isset($attributes['parent_id'])) {
            return null;
        }

        return (clone $query)->whereKey($attributes['parent_id'])->lockForUpdate()->firstOrFail();
    }

    private function assertTemperatureCompatible(?InventoryLocation $parent, ?string $temperatureZone): void
    {
        if ($parent === null) {
            return;
        }

        $required = $temperatureZone === null
            ? TemperatureZone::Ambient
            : TemperatureZone::tryFrom($temperatureZone);

        if (! $required instanceof TemperatureZone) {
            throw new InvalidArgumentException('Invalid temperature zone.');
        }

        if ($parent->canStoreTemperatureZone($required)) {
            return;
        }

        $parentZone = $parent->getTemperatureZoneEnum() ?? TemperatureZone::Ambient;

        throw new InvalidArgumentException(sprintf(
            'Temperature zone mismatch: %s cannot be placed within %s',
            $required->label(),
            $parentZone->label(),
        ));
    }

    /** @param array<string, mixed> $attributes
     * @return array<string, mixed>
     */
    private function editable(array $attributes): array
    {
        return Arr::except($attributes, ['id', 'owner_type', 'owner_id', 'path', 'depth']);
    }
}
