<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Inventory\Fixtures\InventoryItem;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Support\EloquentRecordReference;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Inventory\Contracts\LocationReferenceCheck;
use AIArmada\Inventory\Enums\TemperatureZone;
use AIArmada\Inventory\Features\Reservations\Models\InventoryAllocation;
use AIArmada\Inventory\Features\Stock\Actions\SaveInventoryLocation;
use AIArmada\Inventory\Features\Stock\Models\InventoryLevel;
use AIArmada\Inventory\Features\Stock\Models\InventoryLocation;
use AIArmada\Inventory\Features\Traceability\Persistence\SerialService;
use AIArmada\Inventory\Platform\ExtensionRegistry;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;

describe('InventoryLocation', function (): void {
    it('can create inventory location', function (): void {
        $location = InventoryLocation::factory()->create([
            'name' => 'Main Warehouse',
            'code' => 'MAIN',
            'is_active' => true,
        ]);

        expect($location)->toBeInstanceOf(InventoryLocation::class);
        expect($location->name)->toBe('Main Warehouse');
        expect($location->code)->toBe('MAIN');
        expect($location->is_active)->toBeTrue();
    });

    it('scope active', function (): void {
        InventoryLocation::factory()->create(['is_active' => true]);
        InventoryLocation::factory()->create(['is_active' => true]);
        InventoryLocation::factory()->create(['is_active' => false]);

        $activeLocations = InventoryLocation::active()->get();

        expect($activeLocations)->toHaveCount(2);
    });

    it('is default', function (): void {
        $defaultLocation = app(SaveInventoryLocation::class)->getOrCreateDefault();
        $regularLocation = InventoryLocation::factory()->create(['code' => 'REGULAR']);

        expect($defaultLocation->isDefault())->toBeTrue();
        expect($regularLocation->isDefault())->toBeFalse();
    });

    it('rejects deleting a location with inventory levels', function (): void {
        $location = InventoryLocation::factory()->create();
        $item = InventoryItem::create(['name' => 'Test Item']);

        $level = InventoryLevel::factory()->create([
            'location_id' => $location->id,
            'inventoryable_type' => $item->getMorphClass(),
            'inventoryable_id' => $item->getKey(),
        ]);
        $levelId = $level->id;

        expect($location->delete())->toBeFalse()
            ->and(InventoryLevel::find($levelId))->not->toBeNull()
            ->and($location->fresh())->not->toBeNull();
    });

    it('depth property', function (): void {
        $root = InventoryLocation::factory()->create();
        $child = InventoryLocation::factory()->create(['parent_id' => $root->id]);
        $grandchild = InventoryLocation::factory()->create(['parent_id' => $child->id]);

        expect($root->depth)->toBe(0);
        expect($child->depth)->toBe(1);
        expect($grandchild->depth)->toBe(2);
    });

    it('scope by priority', function (): void {
        $low = InventoryLocation::factory()->create(['priority' => 10]);
        $high = InventoryLocation::factory()->create(['priority' => 100]);
        $mid = InventoryLocation::factory()->create(['priority' => 50]);

        $sorted = InventoryLocation::byPriority()->get();

        expect($sorted->first()->id)->toBe($high->id);
        expect($sorted->last()->id)->toBe($low->id);
    });

    it('get or create default', function (): void {
        $default = app(SaveInventoryLocation::class)->getOrCreateDefault();

        expect($default)->toBeInstanceOf(InventoryLocation::class);
        expect($default->code)->toBe(InventoryLocation::DEFAULT_LOCATION_CODE);
        expect($default->is_active)->toBeTrue();

        // Calling again should return same location
        $default2 = app(SaveInventoryLocation::class)->getOrCreateDefault();
        expect($default2->id)->toBe($default->id);
    });

    it('get or create default requires explicit global context when owner mode is enabled', function (): void {
        config([
            'inventory.owner.enabled' => true,
            'inventory.owner.include_global' => false,
        ]);

        app()->instance(OwnerResolverInterface::class, new class implements OwnerResolverInterface
        {
            public function resolve(): ?RecordReference
            {
                return null;
            }
        });

        expect(fn () => app(SaveInventoryLocation::class)->getOrCreateDefault())
            ->toThrow(RuntimeException::class, 'Default location creation requires an owner context or explicit global context.');

        $default = OwnerContext::withOwner(null, fn (): InventoryLocation => app(SaveInventoryLocation::class)->getOrCreateDefault());

        expect($default->isDefault())->toBeTrue();
    });

    it('creates distinct owned default locations even with automatic owner assignment disabled', function (): void {
        config([
            'inventory.owner.enabled' => true,
            'inventory.owner.include_global' => true,
            'inventory.owner.auto_assign_on_create' => false,
        ]);

        $firstOwner = InventoryItem::create(['name' => 'First Owner']);
        $secondOwner = InventoryItem::create(['name' => 'Second Owner']);

        $first = OwnerContext::withOwner($firstOwner, fn (): InventoryLocation => app(SaveInventoryLocation::class)->getOrCreateDefault());
        $second = OwnerContext::withOwner($secondOwner, fn (): InventoryLocation => app(SaveInventoryLocation::class)->getOrCreateDefault());

        expect($first->belongsToOwner($firstOwner))->toBeTrue()
            ->and($second->belongsToOwner($secondOwner))->toBeTrue()
            ->and($first->id)->not->toBe($second->id)
            ->and(OwnerContext::withOwner($firstOwner, fn (): string => app(SaveInventoryLocation::class)->getOrCreateDefault()->id))->toBe($first->id);
    });

    it('owner columns are not mass assignable', function (): void {
        config([
            'inventory.owner.enabled' => true,
            'inventory.owner.include_global' => false,
        ]);

        $owner = InventoryItem::create(['name' => 'Owner']);
        $otherOwner = InventoryItem::create(['name' => 'Other Owner']);

        app()->instance(OwnerResolverInterface::class, new class($owner) implements OwnerResolverInterface
        {
            public function __construct(private readonly ?Model $owner) {}

            public function resolve(): ?RecordReference
            {
                return EloquentRecordReference::fromModel($this->owner);
            }
        });

        $location = InventoryLocation::create([
            'code' => 'SAFE-OWNER',
            'name' => 'Safe Owner Location',
            'owner_type' => $otherOwner->getMorphClass(),
            'owner_id' => $otherOwner->getKey(),
        ]);

        expect($location->owner_type)->toBe($owner->getMorphClass())
            ->and((string) $location->owner_id)->toBe((string) $owner->getKey());
    });

    it('forged owner columns are rejected when set outside mass assignment', function (): void {
        config([
            'inventory.owner.enabled' => true,
            'inventory.owner.include_global' => false,
        ]);

        $owner = InventoryItem::create(['name' => 'Owner']);
        $otherOwner = InventoryItem::create(['name' => 'Other Owner']);

        app()->instance(OwnerResolverInterface::class, new class($owner) implements OwnerResolverInterface
        {
            public function __construct(private readonly ?Model $owner) {}

            public function resolve(): ?RecordReference
            {
                return EloquentRecordReference::fromModel($this->owner);
            }
        });

        expect(fn () => InventoryLocation::factory()->create([
            'code' => 'FORGED-OWNER',
            'owner_type' => $otherOwner->getMorphClass(),
            'owner_id' => $otherOwner->getKey(),
        ]))->toThrow(AuthorizationException::class, 'Cross-owner save blocked for AIArmada\Inventory\Features\Stock\Models\InventoryLocation.');
    });

    it('has available capacity', function (): void {
        $withCapacity = InventoryLocation::factory()->create([
            'capacity' => 100,
            'current_utilization' => 80,
        ]);
        $noCapacity = InventoryLocation::factory()->create([
            'capacity' => null,
        ]);

        expect($withCapacity->hasAvailableCapacity(15))->toBeTrue();
        expect($withCapacity->hasAvailableCapacity(25))->toBeFalse();
        expect($noCapacity->hasAvailableCapacity(1000))->toBeTrue();
    });

    it('get utilization percentage', function (): void {
        $location = InventoryLocation::factory()->create([
            'capacity' => 100,
            'current_utilization' => 75,
        ]);
        $noCapacity = InventoryLocation::factory()->create([
            'capacity' => null,
        ]);

        expect($location->getUtilizationPercentage())->toBe(75.0);
        expect($noCapacity->getUtilizationPercentage())->toBeNull();
    });

    it('coordinates', function (): void {
        $location = InventoryLocation::factory()->create();
        $location->setCoordinates(10.5, 20.3, 5.0);
        $location->save();

        $coords = $location->getCoordinates();

        expect($coords['x'])->toBe('10.50');
        expect($coords['y'])->toBe('20.30');
        expect($coords['z'])->toBe('5.00');
    });

    it('distance to', function (): void {
        $location1 = InventoryLocation::factory()->create([
            'coordinate_x' => 0,
            'coordinate_y' => 0,
            'coordinate_z' => 0,
        ]);
        $location2 = InventoryLocation::factory()->create([
            'coordinate_x' => 3,
            'coordinate_y' => 4,
            'coordinate_z' => 0,
        ]);

        $distance = $location1->distanceTo($location2);

        expect($distance)->toBe(5.0);
    });

    it('distance to returns null when no coordinates', function (): void {
        $location1 = InventoryLocation::factory()->create([
            'coordinate_x' => null,
        ]);
        $location2 = InventoryLocation::factory()->create([
            'coordinate_x' => 10,
        ]);

        expect($location1->distanceTo($location2))->toBeNull();
    });

    it('scope with temperature zone', function (): void {
        InventoryLocation::factory()->create(['temperature_zone' => TemperatureZone::Chilled->value]);
        InventoryLocation::factory()->create(['temperature_zone' => TemperatureZone::Frozen->value]);
        InventoryLocation::factory()->create(['temperature_zone' => TemperatureZone::Chilled->value]);

        $chilled = InventoryLocation::withTemperatureZone(TemperatureZone::Chilled)->get();
        $frozen = InventoryLocation::withTemperatureZone(TemperatureZone::Frozen)->get();

        expect($chilled)->toHaveCount(2);
        expect($frozen)->toHaveCount(1);
    });

    it('scope hazmat certified', function (): void {
        InventoryLocation::factory()->create(['is_hazmat_certified' => true]);
        InventoryLocation::factory()->create(['is_hazmat_certified' => false]);
        InventoryLocation::factory()->create(['is_hazmat_certified' => true]);

        $hazmat = InventoryLocation::hazmatCertified()->get();

        expect($hazmat)->toHaveCount(2);
    });

    it('scope with available capacity', function (): void {
        // Location with capacity but full
        InventoryLocation::factory()->create([
            'capacity' => 100,
            'current_utilization' => 100,
        ]);
        // Location with capacity and space
        InventoryLocation::factory()->create([
            'capacity' => 100,
            'current_utilization' => 50,
        ]);
        // Location with unlimited capacity
        InventoryLocation::factory()->create([
            'capacity' => null,
        ]);

        $available = InventoryLocation::withAvailableCapacity(10)->get();

        expect($available)->toHaveCount(2); // One with space + one unlimited
    });

    it('scope by pick sequence', function (): void {
        $third = InventoryLocation::factory()->create(['pick_sequence' => 30]);
        $first = InventoryLocation::factory()->create(['pick_sequence' => 10]);
        $second = InventoryLocation::factory()->create(['pick_sequence' => 20]);

        $sorted = InventoryLocation::byPickSequence()->get();

        expect($sorted->first()->id)->toBe($first->id);
        expect($sorted->last()->id)->toBe($third->id);
    });

    it('get temperature zone enum', function (): void {
        $withZone = InventoryLocation::factory()->create([
            'temperature_zone' => TemperatureZone::Frozen->value,
        ]);
        $withoutZone = InventoryLocation::factory()->create([
            'temperature_zone' => null,
        ]);

        expect($withZone->getTemperatureZoneEnum())->toBe(TemperatureZone::Frozen);
        expect($withoutZone->getTemperatureZoneEnum())->toBeNull();
    });

    it('can store temperature zone', function (): void {
        $chilledLocation = InventoryLocation::factory()->create([
            'temperature_zone' => TemperatureZone::Chilled->value,
        ]);
        $noZoneLocation = InventoryLocation::factory()->create([
            'temperature_zone' => null,
        ]);

        // Same zone should be compatible
        expect($chilledLocation->canStoreTemperatureZone(TemperatureZone::Chilled))->toBeTrue();
        // Chilled is not compatible with Frozen
        expect($chilledLocation->canStoreTemperatureZone(TemperatureZone::Frozen))->toBeFalse();
        // No zone = ambient, only ambient is compatible
        expect($noZoneLocation->canStoreTemperatureZone(TemperatureZone::Ambient))->toBeTrue();
        expect($noZoneLocation->canStoreTemperatureZone(TemperatureZone::Chilled))->toBeFalse();
    });

    it('can store hazmat', function (): void {
        $certified = InventoryLocation::factory()->create(['is_hazmat_certified' => true]);
        $notCertified = InventoryLocation::factory()->create(['is_hazmat_certified' => false]);

        expect($certified->canStoreHazmat())->toBeTrue();
        expect($notCertified->canStoreHazmat())->toBeFalse();
    });

    it('preserves allocations when location deletion is rejected', function (): void {
        $location = InventoryLocation::factory()->create();
        $item = InventoryItem::create(['name' => 'Test Item']);

        $level = InventoryLevel::factory()->create([
            'location_id' => $location->id,
            'inventoryable_type' => $item->getMorphClass(),
            'inventoryable_id' => $item->getKey(),
        ]);

        $allocation = InventoryAllocation::factory()->create([
            'location_id' => $location->id,
            'level_id' => $level->id,
            'inventoryable_type' => $item->getMorphClass(),
            'inventoryable_id' => $item->getKey(),
            'quantity' => 10,
        ]);
        $allocationId = $allocation->id;

        expect($location->delete())->toBeFalse()
            ->and(InventoryAllocation::find($allocationId))->not->toBeNull();
    });

    it('scope for owner when disabled', function (): void {
        config(['inventory.owner.enabled' => false]);

        $location1 = InventoryLocation::factory()->create();
        $location2 = InventoryLocation::factory()->create();

        // When disabled, forOwner should return all records
        $result = InventoryLocation::forOwner(null)->get();

        expect($result)->toHaveCount(2);
    });

    it('scope for owner with owner enabled and null', function (): void {
        config([
            'inventory.owner.enabled' => true,
            'inventory.owner.include_global' => true,
        ]);

        // Create global location (no owner)
        $globalLocation = OwnerContext::withOwner(null, fn (): InventoryLocation => InventoryLocation::factory()->create());

        // When owner is null and includeGlobal is true (default), return ownerless
        $result = InventoryLocation::forOwner(null, true)->get();

        expect($result->pluck('id')->toArray())->toContain($globalLocation->id);
    });

    it('scope for owner with owner model', function (): void {
        config([
            'inventory.owner.enabled' => true,
            'inventory.owner.include_global' => true,
        ]);

        $owner = InventoryItem::create(['name' => 'Owner Item']);

        app()->instance(OwnerResolverInterface::class, new class($owner) implements OwnerResolverInterface
        {
            public function __construct(private readonly ?Model $owner) {}

            public function resolve(): ?RecordReference
            {
                return EloquentRecordReference::fromModel($this->owner);
            }
        });

        // Create owned location
        $ownedLocation = InventoryLocation::factory()->create();

        // Create global location
        app()->instance(OwnerResolverInterface::class, new class implements OwnerResolverInterface
        {
            public function resolve(): ?RecordReference
            {
                return null;
            }
        });
        $globalLocation = OwnerContext::withOwner(null, fn (): InventoryLocation => InventoryLocation::factory()->create());

        // Create location owned by different owner
        $otherOwner = InventoryItem::create(['name' => 'Other Owner']);
        app()->instance(OwnerResolverInterface::class, new class($otherOwner) implements OwnerResolverInterface
        {
            public function __construct(private readonly ?Model $owner) {}

            public function resolve(): ?RecordReference
            {
                return EloquentRecordReference::fromModel($this->owner);
            }
        });
        $otherLocation = InventoryLocation::factory()->create();

        // With includeGlobal true, should get owner's + global
        $result = InventoryLocation::withoutGlobalScopes()->forOwner($owner, true)->get();

        expect($result->pluck('id')->toArray())->toContain($ownedLocation->id);
        expect($result->pluck('id')->toArray())->toContain($globalLocation->id);
        expect($result->pluck('id')->toArray())->not->toContain($otherLocation->id);
    });

    it('scope for owner exclude global', function (): void {
        config(['inventory.owner.enabled' => true]);

        $owner = InventoryItem::create(['name' => 'Owner Item']);

        app()->instance(OwnerResolverInterface::class, new class($owner) implements OwnerResolverInterface
        {
            public function __construct(private readonly ?Model $owner) {}

            public function resolve(): ?RecordReference
            {
                return EloquentRecordReference::fromModel($this->owner);
            }
        });

        // Create owned location
        $ownedLocation = InventoryLocation::factory()->create();

        // Create global location
        app()->instance(OwnerResolverInterface::class, new class implements OwnerResolverInterface
        {
            public function resolve(): ?RecordReference
            {
                return null;
            }
        });
        $globalLocation = OwnerContext::withOwner(null, fn (): InventoryLocation => InventoryLocation::factory()->create());

        // With includeGlobal false, should only get owner's
        $result = InventoryLocation::withoutGlobalScopes()->forOwner($owner, false)->get();

        expect($result->pluck('id')->toArray())->toContain($ownedLocation->id);
        expect($result->pluck('id')->toArray())->not->toContain($globalLocation->id);
    });

    it('get utilization percentage with zero capacity', function (): void {
        $location = InventoryLocation::factory()->create([
            'capacity' => 0,
            'current_utilization' => 0,
        ]);

        expect($location->getUtilizationPercentage())->toBeNull();
    });

    it('set coordinates returns self', function (): void {
        $location = InventoryLocation::factory()->create();

        $result = $location->setCoordinates(5.0, 10.0, 15.0);

        expect($result)->toBe($location);
        expect($location->coordinate_x)->toBe('5.00');
        expect($location->coordinate_y)->toBe('10.00');
        expect($location->coordinate_z)->toBe('15.00');
    });

    it('distance with null y and z', function (): void {
        $location1 = InventoryLocation::factory()->create([
            'coordinate_x' => 0,
            'coordinate_y' => null,
            'coordinate_z' => null,
        ]);
        $location2 = InventoryLocation::factory()->create([
            'coordinate_x' => 10,
            'coordinate_y' => null,
            'coordinate_z' => null,
        ]);

        $distance = $location1->distanceTo($location2);

        expect($distance)->toBe(10.0);
    });
});

it('preserves a location referenced only by a shipped serial history', function (): void {
    $location = InventoryLocation::factory()->create();
    $item = InventoryItem::create(['name' => 'Tracked item']);
    $service = app(SerialService::class);
    $serial = $service->register($item, 'SN-HISTORY-LOCATION', $location->id);
    $serial->update(['location_id' => null]);

    expect($location->delete())->toBeFalse()
        ->and($location->fresh())->not->toBeNull()
        ->and($serial->history()->count())->toBe(1);
});

it('registers every operational location reference guard and allows unreferenced deletion', function (): void {
    $location = InventoryLocation::factory()->create();
    $checks = app(ExtensionRegistry::class)->resolve('stock.location-references', LocationReferenceCheck::class);

    expect($checks)->toHaveCount(5);

    foreach ($checks as $check) {
        expect($check)->toBeInstanceOf(LocationReferenceCheck::class)
            ->and($check->exists($location->id))->toBeFalse();
    }

    expect($location->delete())->toBeTrue()
        ->and($location->fresh())->toBeNull();
});
