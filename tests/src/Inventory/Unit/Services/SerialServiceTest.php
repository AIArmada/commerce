<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Inventory\Fixtures\InventoryItem;
use AIArmada\Inventory\Enums\SerialCondition;
use AIArmada\Inventory\Features\Stock\Models\InventoryLocation;
use AIArmada\Inventory\Features\Traceability\Models\InventoryBatch;
use AIArmada\Inventory\Features\Traceability\Models\InventorySerial;
use AIArmada\Inventory\Features\Traceability\Models\InventorySerialHistory;
use AIArmada\Inventory\Features\Traceability\Persistence\SerialService;
use AIArmada\Inventory\Features\Traceability\Queries\SerialLookupService;
use AIArmada\Inventory\Features\Traceability\States\Available;
use AIArmada\Inventory\Features\Traceability\States\Disposed;
use AIArmada\Inventory\Features\Traceability\States\InRepair;
use AIArmada\Inventory\Features\Traceability\States\Reserved;
use AIArmada\Inventory\Features\Traceability\States\Returned;
use AIArmada\Inventory\Features\Traceability\States\SerialStatus;
use AIArmada\Inventory\Features\Traceability\States\Shipped;
use AIArmada\Inventory\Features\Traceability\States\Sold;
use Carbon\CarbonImmutable;

describe('SerialService', function (): void {
    beforeEach(function (): void {
        $this->service = app(SerialService::class);
        $this->item = InventoryItem::create(['name' => 'Test Item']);
        $this->location = InventoryLocation::factory()->create(['is_active' => true]);
    });

    it('register serial', function (): void {
        $serial = $this->service->register(
            $this->item,
            'SN-001',
            $this->location->id,
            null,
            SerialCondition::New,
            1000,
            CarbonImmutable::now()->addYear(),
            '11111111-1111-4111-8111-000000000001'
        );

        expect($serial)->toBeInstanceOf(InventorySerial::class);
        expect($serial->serial_number)->toBe('SN-001');
        expect($serial->status)->toBeInstanceOf(Available::class);
        expect($serial->condition)->toBe(SerialCondition::New->value);
        expect($serial->history)->toHaveCount(1);
    });

    it('find by serial number', function (): void {
        InventorySerial::factory()->create([
            'serial_number' => 'SN-FIND',
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
        ]);

        $found = app(SerialLookupService::class)->findBySerialNumber('SN-FIND');

        expect($found)->not->toBeNull();
        expect($found->serial_number)->toBe('SN-FIND');
    });

    it('find by serial number returns null when not found', function (): void {
        $found = app(SerialLookupService::class)->findBySerialNumber('NONEXISTENT');

        expect($found)->toBeNull();
    });

    it('get serials for model', function (): void {
        InventorySerial::factory()->count(3)->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
        ]);

        $serials = app(SerialLookupService::class)->getForModel($this->item);

        expect($serials)->toHaveCount(3);
    });

    it('get available serials', function (): void {
        InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'status' => SerialStatus::normalize(Available::class),
            'condition' => SerialCondition::New->value,
        ]);
        InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'status' => SerialStatus::normalize(Sold::class),
        ]);

        $available = app(SerialLookupService::class)->getAvailableForSale($this->item, $this->location->id);

        expect($available)->toHaveCount(1);
    });

    it('transfer serial', function (): void {
        $serial = InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
        ]);
        $newLocation = InventoryLocation::factory()->create();

        $transferred = $this->service->transfer($serial, $newLocation->id, '11111111-1111-4111-8111-000000000001', 'Moving to warehouse B');

        expect($transferred->location_id)->toBe($newLocation->id);
    });

    it('rejects moving or returning a serial to a location inconsistent with its batch', function (): void {
        $batch = InventoryBatch::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
        ]);
        $serial = $this->service->register($this->item, 'SN-BATCH-LOCATION', $this->location->id, $batch->id);
        $destination = InventoryLocation::factory()->create();

        expect(fn () => $this->service->transfer($serial, $destination->id))
            ->toThrow(InvalidArgumentException::class, 'Batch does not match the serial item or location')
            ->and($serial->fresh()->location_id)->toBe($this->location->id)
            ->and($serial->history()->count())->toBe(1);

        $serial->update(['status' => SerialStatus::normalize(Shipped::class), 'location_id' => null]);

        expect(fn () => $this->service->processReturn($serial, $destination->id, SerialCondition::Used))
            ->toThrow(InvalidArgumentException::class, 'Batch does not match the serial item or location')
            ->and($serial->fresh()->status)->toBeInstanceOf(Shipped::class)
            ->and($serial->fresh()->location_id)->toBeNull()
            ->and($serial->history()->count())->toBe(1);

        expect($this->service->processReturn($serial, $this->location->id, SerialCondition::Used)->status)
            ->toBeInstanceOf(Returned::class);
    });

    it('reserve serial', function (): void {
        $serial = InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'status' => SerialStatus::normalize(Available::class),
        ]);

        $reserved = $this->service->reserve($serial, '11111111-1111-4111-8111-000000000002', '11111111-1111-4111-8111-000000000001');

        expect($reserved->status)->toBeInstanceOf(Reserved::class);
    });

    it('reserve serial throws for invalid status', function (): void {
        $serial = InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'status' => SerialStatus::normalize(Sold::class),
        ]);

        $this->service->reserve($serial, '11111111-1111-4111-8111-000000000002');
    })->throws(InvalidArgumentException::class);

    it('release serial', function (): void {
        $serial = InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'status' => SerialStatus::normalize(Reserved::class),
        ]);

        $released = $this->service->release($serial, '11111111-1111-4111-8111-000000000001');

        expect($released->status)->toBeInstanceOf(Available::class);
    });

    it('sell serial', function (): void {
        $serial = InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'status' => SerialStatus::normalize(Reserved::class),
        ]);

        $sold = $this->service->sell($serial, '11111111-1111-4111-8111-000000000002', '11111111-1111-4111-8111-000000000003', '11111111-1111-4111-8111-000000000001');

        expect($sold->status)->toBeInstanceOf(Sold::class);
        expect($sold->order_id)->toBe('11111111-1111-4111-8111-000000000002');
        expect($sold->customer_id)->toBe('11111111-1111-4111-8111-000000000003');
    });

    it('ship serial', function (): void {
        $serial = InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'status' => SerialStatus::normalize(Sold::class),
        ]);

        $shipped = $this->service->ship($serial, 'TRACK-123', '11111111-1111-4111-8111-000000000001');

        expect($shipped->status)->toBeInstanceOf(Shipped::class);
        expect($shipped->location_id)->toBeNull();
    });

    it('process return', function (): void {
        $serial = InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'status' => SerialStatus::normalize(Shipped::class),
        ]);

        $returned = $this->service->processReturn(
            $serial,
            $this->location->id,
            SerialCondition::Used,
            'Customer returned',
            '11111111-1111-4111-8111-000000000001'
        );

        expect($returned->status)->toBeInstanceOf(Returned::class);
        expect($returned->condition)->toBe(SerialCondition::Used->value);
        expect($returned->location_id)->toBe($this->location->id);
    });

    it('start repair', function (): void {
        $serial = InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'status' => SerialStatus::normalize(Returned::class),
        ]);

        $inRepair = $this->service->startRepair($serial, 'Screen damage', '11111111-1111-4111-8111-000000000001');

        expect($inRepair->status)->toBeInstanceOf(InRepair::class);
    });

    it('complete repair', function (): void {
        $serial = InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'status' => SerialStatus::normalize(InRepair::class),
            'condition' => SerialCondition::Damaged->value,
        ]);

        $repaired = $this->service->completeRepair($serial, SerialCondition::Refurbished, 'Repaired successfully', '11111111-1111-4111-8111-000000000001');

        expect($repaired->status)->toBeInstanceOf(Available::class);
        expect($repaired->condition)->toBe(SerialCondition::Refurbished->value);
    });

    it('dispose', function (): void {
        $serial = InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'status' => SerialStatus::normalize(Returned::class),
            'condition' => SerialCondition::Damaged->value,
        ]);

        $disposed = $this->service->dispose($serial, 'Beyond repair', '11111111-1111-4111-8111-000000000001');

        expect($disposed->status)->toBeInstanceOf(Disposed::class);
        expect($disposed->location_id)->toBeNull();
    });

    it('update warranty', function (): void {
        $serial = InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'warranty_expires_at' => CarbonImmutable::now()->addYear(),
        ]);

        $newExpiry = CarbonImmutable::now()->addYears(2);
        $updated = $this->service->updateWarranty($serial, $newExpiry, 'Extended warranty', '11111111-1111-4111-8111-000000000001');

        expect($updated->warranty_expires_at->toDateString())->toBe($newExpiry->toDateString());
    });

    it('get history', function (): void {
        $serial = $this->service->register($this->item, 'SN-HISTORY', $this->location->id);
        $this->service->reserve($serial->fresh(), '11111111-1111-4111-8111-000000000002');
        $this->service->release($serial->fresh());

        $history = app(SerialLookupService::class)->getHistory($serial, 10);

        expect($history)->toHaveCount(3);
    });

    it('get history with limit', function (): void {
        $serial = $this->service->register($this->item, 'SN-LIMIT', $this->location->id);
        $this->service->reserve($serial->fresh(), '11111111-1111-4111-8111-000000000002');
        $this->service->release($serial->fresh());
        $this->service->reserve($serial->fresh(), 'order-456');

        $history = app(SerialLookupService::class)->getHistory($serial, 2);

        expect($history)->toHaveCount(2);
    });
});

it('rejects a second reservation from a stale serial instance', function (): void {
    $item = InventoryItem::create(['name' => 'Serialized item']);
    $service = app(SerialService::class);
    $serial = $service->register($item, 'SN-STALE-RESERVATION');
    $stale = $serial->fresh();

    $service->reserve($serial, 'order-1');

    expect(fn () => $service->reserve($stale, 'order-2'))
        ->toThrow(InvalidArgumentException::class);

    expect($serial->fresh()->status)->toBeInstanceOf(Reserved::class)
        ->and($serial->history()->count())->toBe(2);
});

it('rejects reserving or selling a serial in an unsellable condition', function (SerialCondition $condition): void {
    $item = InventoryItem::create(['name' => 'Serialized item']);
    $service = app(SerialService::class);
    $serial = $service->register($item, 'SN-UNSELLABLE', condition: $condition);

    expect(fn () => $service->reserve($serial, 'order-1'))
        ->toThrow(InvalidArgumentException::class, 'Serial condition is not sellable')
        ->and(fn () => $service->sell($serial, 'order-1'))
        ->toThrow(InvalidArgumentException::class, 'Serial condition is not sellable');

    expect($serial->fresh()->status)->toBeInstanceOf(Available::class)
        ->and($serial->fresh()->order_id)->toBeNull()
        ->and($serial->history()->count())->toBe(1);
})->with([SerialCondition::Damaged, SerialCondition::ForParts]);

it('checks the persisted condition when selling a reserved serial', function (): void {
    $item = InventoryItem::create(['name' => 'Serialized item']);
    $service = app(SerialService::class);
    $serial = $service->register($item, 'SN-STALE-CONDITION');
    $reserved = $service->reserve($serial, 'order-1');
    $reserved->fresh()->update(['condition' => SerialCondition::Damaged->value]);

    expect(fn () => $service->sell($reserved, 'order-1'))
        ->toThrow(InvalidArgumentException::class, 'Serial condition is not sellable');

    expect($reserved->fresh()->status)->toBeInstanceOf(Reserved::class)
        ->and($reserved->history()->count())->toBe(2);
});

it('rolls back serial registration when history creation is cancelled', function (): void {
    $item = InventoryItem::create(['name' => 'Cancelled serial']);
    $location = InventoryLocation::factory()->create(['is_active' => true]);
    $service = app(SerialService::class);

    InventorySerialHistory::creating(static fn (): bool => false);

    try {
        expect(fn () => $service->register($item, 'CANCELLED-HISTORY', $location->id))
            ->toThrow(RuntimeException::class, 'Serial history creation was cancelled.')
            ->and(InventorySerial::query()->where('serial_number', 'CANCELLED-HISTORY')->exists())->toBeFalse();
    } finally {
        InventorySerialHistory::flushEventListeners();
        InventorySerialHistory::clearBootedModels();
    }
});
