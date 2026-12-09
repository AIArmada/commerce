<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Inventory\Fixtures\InventoryItem;
use AIArmada\Inventory\Data\AllocationStrategy;
use AIArmada\Inventory\Enums\AlertStatus;
use AIArmada\Inventory\Features\Backorders\Models\InventoryBackorder;
use AIArmada\Inventory\Features\Reservations\Models\InventoryAllocation;
use AIArmada\Inventory\Features\Stock\Actions\DeleteInventoryLevel;
use AIArmada\Inventory\Features\Stock\Actions\UpdateInventoryLevel;
use AIArmada\Inventory\Features\Stock\Models\InventoryLevel;
use AIArmada\Inventory\Features\Stock\Models\InventoryLocation;
use AIArmada\Inventory\Features\Stock\Models\InventoryMovement;
use AIArmada\Inventory\Features\Stock\Persistence\ReservationStockStore;
use AIArmada\Inventory\Features\Stock\Services\InventoryService;
use AIArmada\Inventory\Features\Traceability\Models\InventoryBatch;
use AIArmada\Inventory\Features\Traceability\Models\InventorySerial;
use AIArmada\Inventory\Features\Valuation\Models\InventoryCostLayer;
use AIArmada\Inventory\Features\Valuation\Models\InventoryStandardCost;

describe('InventoryLevel', function (): void {
    beforeEach(function (): void {
        $this->item = InventoryItem::create(['name' => 'Test Item']);
        $this->location = InventoryLocation::factory()->create([
            'name' => 'Test Location',
            'code' => 'TEST',
        ]);
    });

    it('persists stock quantities and resolves inventory relationships', function (): void {
        $level = InventoryLevel::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'quantity_on_hand' => 100,
            'quantity_reserved' => 20,
        ]);

        expect($level)->toBeInstanceOf(InventoryLevel::class);
        expect($level->quantity_on_hand)->toBe(100);
        expect($level->quantity_reserved)->toBe(20);
        expect($level->available)->toBe(80);
        expect($level->location)->not->toBeNull();
        expect($level->location->id)->toBe($this->location->id);
        expect($level->inventoryable)->not->toBeNull();
        expect($level->inventoryable->id)->toBe($this->item->id);
    });

    it('available never goes below zero', function (): void {
        $level = InventoryLevel::factory()->create([
            'quantity_on_hand' => 10,
            'quantity_reserved' => 50,
        ]);

        expect($level->available)->toBe(0);
    });

    it('is low stock returns true when below threshold', function (): void {
        $level = InventoryLevel::factory()->create([
            'quantity_on_hand' => 5,
            'quantity_reserved' => 0,
            'reorder_point' => 10,
        ]);

        expect($level->isLowStock())->toBeTrue();
    });

    it('is low stock returns false when above threshold', function (): void {
        $level = InventoryLevel::factory()->create([
            'quantity_on_hand' => 50,
            'quantity_reserved' => 0,
            'reorder_point' => 10,
        ]);

        expect($level->isLowStock())->toBeFalse();
    });

    it('is low stock uses custom threshold', function (): void {
        $level = InventoryLevel::factory()->create([
            'quantity_on_hand' => 15,
            'quantity_reserved' => 0,
            'reorder_point' => 10,
        ]);

        expect($level->isLowStock(20))->toBeTrue();
        expect($level->isLowStock(10))->toBeFalse();
    });

    it('is safety stock breached returns true when below', function (): void {
        $level = InventoryLevel::factory()->create([
            'quantity_on_hand' => 5,
            'quantity_reserved' => 0,
            'safety_stock' => 10,
        ]);

        expect($level->isSafetyStockBreached())->toBeTrue();
    });

    it('is safety stock breached returns false when no safety stock', function (): void {
        $level = InventoryLevel::factory()->create([
            'quantity_on_hand' => 5,
            'quantity_reserved' => 0,
            'safety_stock' => null,
        ]);

        expect($level->isSafetyStockBreached())->toBeFalse();
    });

    it('is over stocked returns true when above max', function (): void {
        $level = InventoryLevel::factory()->create([
            'quantity_on_hand' => 150,
            'max_stock' => 100,
        ]);

        expect($level->isOverStocked())->toBeTrue();
    });

    it('is over stocked returns false when no max stock', function (): void {
        $level = InventoryLevel::factory()->create([
            'quantity_on_hand' => 1000,
            'max_stock' => null,
        ]);

        expect($level->isOverStocked())->toBeFalse();
    });

    it('get alert status enum returns none when null', function (): void {
        $level = InventoryLevel::factory()->create([
            'alert_status' => null,
        ]);

        expect($level->getAlertStatusEnum())->toBe(AlertStatus::None);
    });

    it('get alert status enum returns correct status', function (): void {
        $level = InventoryLevel::factory()->create([
            'alert_status' => AlertStatus::LowStock->value,
        ]);

        expect($level->getAlertStatusEnum())->toBe(AlertStatus::LowStock);
    });

    it('checks available quantity at and beyond the stock boundary', function (): void {
        $level = InventoryLevel::factory()->create([
            'quantity_on_hand' => 50,
            'quantity_reserved' => 10,
        ]);

        expect($level->hasAvailable(30))->toBeTrue();
        expect($level->hasAvailable(40))->toBeTrue();
        expect($level->hasAvailable(50))->toBeFalse();
    });

    it('get effective allocation strategy uses own strategy', function (): void {
        $fifo = InventoryLevel::factory()->create([
            'allocation_strategy' => AllocationStrategy::FIFO->value,
        ]);

        expect($fifo->getEffectiveAllocationStrategy())->toBe(AllocationStrategy::FIFO);

        $leastStock = InventoryLevel::factory()->create([
            'allocation_strategy' => AllocationStrategy::LeastStock->value,
        ]);

        expect($leastStock->getEffectiveAllocationStrategy())->toBe(AllocationStrategy::LeastStock);
    });

    it('get effective allocation strategy uses config when null', function (): void {
        config()->set('inventory.allocation_strategy', 'priority');

        $level = InventoryLevel::factory()->create([
            'allocation_strategy' => null,
        ]);

        expect($level->getEffectiveAllocationStrategy())->toBe(AllocationStrategy::Priority);
    });

    it('receives stock through the owning action', function (): void {
        $level = InventoryLevel::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'quantity_on_hand' => 100,
        ]);

        app(InventoryService::class)->receive($this->item, $this->location->id, 25);

        expect($level->fresh()->quantity_on_hand)->toBe(125);
    });

    it('ships stock through the owning action', function (): void {
        $level = InventoryLevel::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'quantity_on_hand' => 100,
        ]);

        app(InventoryService::class)->ship($this->item, $this->location->id, 30);

        expect($level->fresh()->quantity_on_hand)->toBe(70);
    });

    it('increment reserved', function (): void {
        $level = InventoryLevel::factory()->create([
            'quantity_on_hand' => 100,
            'quantity_reserved' => 20,
        ]);

        app(ReservationStockStore::class)->reserve($level->id, 10);

        expect($level->fresh()->quantity_reserved)->toBe(30);
    });

    it('decrement reserved', function (): void {
        $level = InventoryLevel::factory()->create([
            'quantity_on_hand' => 100,
            'quantity_reserved' => 30,
        ]);

        app(ReservationStockStore::class)->release($level->id, 15);

        expect($level->fresh()->quantity_reserved)->toBe(15);
    });

    it('rejects non-positive stock mutation quantities without changing balances', function (): void {
        $level = InventoryLevel::factory()->create([
            'quantity_on_hand' => 100,
            'quantity_reserved' => 20,
        ]);

        foreach ([-1, 0] as $quantity) {
            expect(fn () => app(InventoryService::class)->receive($this->item, $this->location->id, $quantity))->toThrow(InvalidArgumentException::class)
                ->and(fn () => app(InventoryService::class)->ship($this->item, $this->location->id, $quantity))->toThrow(InvalidArgumentException::class)
                ->and(fn () => app(ReservationStockStore::class)->reserve($level->id, $quantity))->toThrow(InvalidArgumentException::class)
                ->and(fn () => app(ReservationStockStore::class)->release($level->id, $quantity))->toThrow(InvalidArgumentException::class);
        }

        expect($level->fresh()->quantity_on_hand)->toBe(100)
            ->and($level->fresh()->quantity_reserved)->toBe(20);
    });

    it('scope at location', function (): void {
        $location2 = InventoryLocation::factory()->create();

        InventoryLevel::factory()->create(['location_id' => $this->location->id]);
        InventoryLevel::factory()->create(['location_id' => $this->location->id]);
        InventoryLevel::factory()->create(['location_id' => $location2->id]);

        $levels = InventoryLevel::atLocation($this->location->id)->get();

        expect($levels)->toHaveCount(2);
    });

    it('scope low stock', function (): void {
        InventoryLevel::factory()->create([
            'quantity_on_hand' => 5,
            'quantity_reserved' => 0,
        ]);
        InventoryLevel::factory()->create([
            'quantity_on_hand' => 50,
            'quantity_reserved' => 0,
        ]);

        $lowStockLevels = InventoryLevel::lowStock(10)->get();

        expect($lowStockLevels)->toHaveCount(1);
    });

    it('scope with available', function (): void {
        InventoryLevel::factory()->create([
            'quantity_on_hand' => 10,
            'quantity_reserved' => 5,
        ]);
        InventoryLevel::factory()->create([
            'quantity_on_hand' => 5,
            'quantity_reserved' => 5,
        ]);

        $available = InventoryLevel::withAvailable(3)->get();

        expect($available)->toHaveCount(1);
    });

    it('scope with alert status', function (): void {
        InventoryLevel::factory()->create(['alert_status' => AlertStatus::LowStock->value]);
        InventoryLevel::factory()->create(['alert_status' => AlertStatus::None->value]);

        $lowStock = InventoryLevel::withAlertStatus(AlertStatus::LowStock)->get();

        expect($lowStock)->toHaveCount(1);
    });

    it('scope needs reorder', function (): void {
        InventoryLevel::factory()->create(['alert_status' => AlertStatus::LowStock->value]);
        InventoryLevel::factory()->create(['alert_status' => AlertStatus::SafetyBreached->value]);
        InventoryLevel::factory()->create(['alert_status' => AlertStatus::OutOfStock->value]);
        InventoryLevel::factory()->create(['alert_status' => AlertStatus::None->value]);

        $needsReorder = InventoryLevel::needsReorder()->get();

        expect($needsReorder)->toHaveCount(3);
    });

    it('scope safety stock breached', function (): void {
        InventoryLevel::factory()->create([
            'quantity_on_hand' => 5,
            'quantity_reserved' => 0,
            'safety_stock' => 10,
        ]);
        InventoryLevel::factory()->create([
            'quantity_on_hand' => 50,
            'quantity_reserved' => 0,
            'safety_stock' => 10,
        ]);

        $breached = InventoryLevel::safetyStockBreached()->get();

        expect($breached)->toHaveCount(1);
    });

    it('scope over stocked', function (): void {
        InventoryLevel::factory()->create([
            'quantity_on_hand' => 150,
            'max_stock' => 100,
        ]);
        InventoryLevel::factory()->create([
            'quantity_on_hand' => 50,
            'max_stock' => 100,
        ]);

        $overStocked = InventoryLevel::overStocked()->get();

        expect($overStocked)->toHaveCount(1);
    });

    it('rejects deleting a level referenced by an allocation', function (): void {
        $level = InventoryLevel::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'quantity_on_hand' => 0,
            'quantity_reserved' => 0,
        ]);

        $allocation = InventoryAllocation::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'level_id' => $level->id,
            'cart_id' => 'cart-1',
            'expires_at' => now()->addHour(),
        ]);

        expect(fn () => app(DeleteInventoryLevel::class)->execute($level))->toThrow(RuntimeException::class, 'level deletion was cancelled')
            ->and(InventoryAllocation::find($allocation->id))->not->toBeNull();
    });
});

it('rejects deleting a stale level after stock is received', function (): void {
    $location = InventoryLocation::factory()->create();
    $level = InventoryLevel::factory()->create([
        'location_id' => $location->id,
        'quantity_on_hand' => 0,
        'quantity_reserved' => 0,
    ]);
    $stale = $level->fresh();
    app(UpdateInventoryLevel::class)->execute($level, ['quantity_on_hand' => 5]);

    expect(fn () => app(DeleteInventoryLevel::class)->execute($stale))->toThrow(RuntimeException::class, 'level deletion was cancelled')
        ->and($level->fresh()->quantity_on_hand)->toBe(5);
});

it('rejects stale stock edits without creating a false movement', function (): void {
    $item = InventoryItem::create(['name' => 'Concurrent Stock']);
    $location = InventoryLocation::factory()->create();
    $level = InventoryLevel::factory()->create([
        'inventoryable_type' => $item->getMorphClass(),
        'inventoryable_id' => $item->getKey(),
        'location_id' => $location->id,
        'quantity_on_hand' => 100,
        'quantity_reserved' => 20,
    ]);
    $stale = $level->fresh();
    app(UpdateInventoryLevel::class)->execute($level, ['quantity_on_hand' => 110]);

    $movements = InventoryMovement::query()->count();

    expect(fn () => app(UpdateInventoryLevel::class)->execute($stale, ['quantity_on_hand' => 90]))
        ->toThrow(RuntimeException::class, 'reload it')
        ->and(fn () => app(UpdateInventoryLevel::class)->execute($level->fresh(), ['quantity_on_hand' => 10]))
        ->toThrow(InvalidArgumentException::class, 'reserved stock')
        ->and($level->fresh()->quantity_on_hand)->toBe(110)
        ->and(InventoryMovement::query()->count())->toBe($movements);
});

it('does not record an adjustment when the stock update is cancelled', function (): void {
    $item = InventoryItem::create(['name' => 'Cancelled Stock']);
    $location = InventoryLocation::factory()->create();
    $level = InventoryLevel::factory()->create([
        'inventoryable_type' => $item->getMorphClass(),
        'inventoryable_id' => $item->getKey(),
        'location_id' => $location->id,
        'quantity_on_hand' => 100,
    ]);
    $movements = InventoryMovement::query()->count();

    InventoryLevel::updating(static fn (InventoryLevel $record): bool => $record->getKey() !== $level->getKey());

    expect(fn () => app(UpdateInventoryLevel::class)->execute($level, ['quantity_on_hand' => 80]))->toThrow(RuntimeException::class, 'level update was cancelled')
        ->and($level->fresh()->quantity_on_hand)->toBe(100)
        ->and(InventoryMovement::query()->count())->toBe($movements);
});

it('rejects changing a persisted stock level identity without affecting balances or movements', function (): void {
    $item = InventoryItem::create(['name' => 'Original Stock Item']);
    $other = InventoryItem::create(['name' => 'Other Stock Item']);
    $location = InventoryLocation::factory()->create();
    $destination = InventoryLocation::factory()->create();
    $level = InventoryLevel::factory()->create([
        'inventoryable_type' => $item->getMorphClass(),
        'inventoryable_id' => $item->getKey(),
        'location_id' => $location->id,
        'quantity_on_hand' => 100,
        'quantity_reserved' => 20,
    ]);

    $movements = InventoryMovement::query()->count();

    foreach ([
        ['inventoryable_id' => $other->getKey()],
        ['inventoryable_type' => 'another-type'],
        ['location_id' => $destination->id],
        ['location_id' => $destination->id, 'quantity_on_hand' => 90],
    ] as $attributes) {
        expect(fn () => $level->fresh()->update($attributes))
            ->toThrow(InvalidArgumentException::class, 'identity cannot be changed');
    }

    $level->refresh();

    expect($level->inventoryable_id)->toBe($item->getKey())
        ->and($level->inventoryable_type)->toBe($item->getMorphClass())
        ->and($level->location_id)->toBe($location->id)
        ->and($level->quantity_on_hand)->toBe(100)
        ->and($level->quantity_reserved)->toBe(20)
        ->and(InventoryMovement::query()->count())->toBe($movements);
});

it('rolls back action-based stock edits when adjustment creation is cancelled', function (): void {
    $item = InventoryItem::create(['name' => 'Rejected Adjustment']);
    $location = InventoryLocation::factory()->create();
    $level = InventoryLevel::factory()->create([
        'inventoryable_type' => $item->getMorphClass(),
        'inventoryable_id' => $item->getKey(),
        'location_id' => $location->id,
        'quantity_on_hand' => 100,
    ]);

    $movements = InventoryMovement::query()->count();

    InventoryMovement::creating(static fn (InventoryMovement $movement): bool => $movement->inventoryable_id !== $item->getKey());

    expect(fn () => app(UpdateInventoryLevel::class)->execute($level->fresh(), ['quantity_on_hand' => 90]))
        ->toThrow(RuntimeException::class, 'movement creation was cancelled')
        ->and(fn () => app(UpdateInventoryLevel::class)->execute($level, ['quantity_on_hand' => 80]))
        ->toThrow(RuntimeException::class, 'movement creation was cancelled')
        ->and($level->fresh()->quantity_on_hand)->toBe(100)
        ->and(InventoryMovement::query()->count())->toBe($movements);
});

it('does not report a cancelled operator edit as successful', function (): void {
    $level = InventoryLevel::factory()->create(['quantity_on_hand' => 100]);

    InventoryLevel::updating(static fn (InventoryLevel $record): bool => $record->getKey() !== $level->getKey());

    expect(fn () => app(UpdateInventoryLevel::class)->execute($level, ['quantity_on_hand' => 80]))
        ->toThrow(RuntimeException::class, 'level update was cancelled')
        ->and($level->fresh()->quantity_on_hand)->toBe(100);
});

it('does not return an unpersisted stock level when creation is cancelled', function (): void {
    $item = InventoryItem::create(['name' => 'Rejected Level']);
    $location = InventoryLocation::factory()->create();

    InventoryLevel::creating(static fn (InventoryLevel $level): bool => $level->inventoryable_id !== $item->getKey());

    expect(fn () => app(InventoryService::class)->getOrCreateLevel($item, $location->id))
        ->toThrow(RuntimeException::class, 'level creation was cancelled')
        ->and(app(InventoryService::class)->getLevel($item, $location->id))->toBeNull();
});

it('rejects direct model balance mutations and deletion outside owning actions', function (): void {
    $level = InventoryLevel::factory()->create(['quantity_on_hand' => 100, 'quantity_reserved' => 20]);
    $movements = InventoryMovement::query()->count();

    expect(fn () => $level->fresh()->update(['quantity_on_hand' => 90]))
        ->toThrow(LogicException::class, 'owning action')
        ->and(fn () => $level->fresh()->forceFill(['quantity_reserved' => 10])->save())
        ->toThrow(LogicException::class, 'owning action')
        ->and(fn () => $level->fresh()->delete())
        ->toThrow(LogicException::class, 'owning action')
        ->and($level->fresh()->quantity_on_hand)->toBe(100)
        ->and($level->fresh()->quantity_reserved)->toBe(20)
        ->and(InventoryMovement::query()->count())->toBe($movements);
});

it('deletes an empty unreferenced level through its owning action', function (): void {
    $level = InventoryLevel::factory()->create(['quantity_on_hand' => 0, 'quantity_reserved' => 0]);

    expect(app(DeleteInventoryLevel::class)->execute($level))->toBeTrue()
        ->and($level->fresh())->toBeNull();
});

it('rejects invalid on-hand quantities before persistence', function (mixed $quantity): void {
    $level = InventoryLevel::factory()->create(['quantity_on_hand' => 100, 'quantity_reserved' => 0]);
    $movements = InventoryMovement::query()->count();

    expect(fn () => app(UpdateInventoryLevel::class)->execute($level, ['quantity_on_hand' => $quantity]))
        ->toThrow(InvalidArgumentException::class)
        ->and($level->fresh()->quantity_on_hand)->toBe(100)
        ->and(InventoryMovement::query()->count())->toBe($movements);
})->with([null, true, 1.5, -1, 'invalid', '1.5', '-1', '2147483648', '999999999999999999999999']);

it('normalizes a numeric on-hand string and records its adjustment', function (): void {
    $level = InventoryLevel::factory()->create(['quantity_on_hand' => 100, 'quantity_reserved' => 0]);
    $movements = InventoryMovement::query()->count();

    $updated = app(UpdateInventoryLevel::class)->execute($level, ['quantity_on_hand' => '080']);

    expect($updated->quantity_on_hand)->toBe(80)
        ->and($level->fresh()->quantity_on_hand)->toBe(80)
        ->and(InventoryMovement::query()->count())->toBe($movements + 1);
});

it('resolves inventory factory types from the configured model without host namespace assumptions', function (): void {
    config()->set('inventory.models.product', InventoryItem::class);
    $location = InventoryLocation::factory()->create();

    foreach ([
        InventoryAllocation::class,
        InventoryBackorder::class,
        InventoryBatch::class,
        InventoryCostLayer::class,
        InventoryLevel::class,
        InventoryMovement::class,
        InventorySerial::class,
        InventoryStandardCost::class,
    ] as $model) {
        $record = $model::factory()->make();

        expect($record->inventoryable_type)->toBe((new InventoryItem)->getMorphClass());
    }

    config()->set('inventory.models.product', 'MissingInventoryModel');

    expect(fn () => InventoryLevel::factory()->make(['location_id' => $location->id]))
        ->toThrow(LogicException::class)
        ->and(InventoryLevel::factory()->make([
            'location_id' => $location->id,
            'inventoryable_type' => (new InventoryItem)->getMorphClass(),
        ])->inventoryable_type)->toBe((new InventoryItem)->getMorphClass());
});
