<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Inventory\Fixtures\InventoryItem;
use AIArmada\Inventory\Features\Stock\EntryPoints\Health\LowStockCheck;
use AIArmada\Inventory\Features\Stock\Models\InventoryLevel;
use AIArmada\Inventory\Features\Stock\Models\InventoryLocation;
use Spatie\Health\Enums\Status;

beforeEach(function (): void {
    $this->item = InventoryItem::create(['name' => 'Test Product']);
    $this->location = InventoryLocation::factory()->create();
    $this->check = new LowStockCheck;
});

describe('LowStockCheck', function (): void {
    it('returns success when all inventory levels are healthy', function (): void {
        InventoryLevel::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'quantity_on_hand' => 100,
        ]);

        $result = $this->check->run();

        expect($result->status->equals(Status::ok()))->toBeTrue();
        expect($result->notificationMessage)->toContain('healthy');
    });

    it('returns warning when items have low stock', function (): void {
        InventoryLevel::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'quantity_on_hand' => 5,
        ]);

        $result = $this->check->run();

        expect($result->status->equals(Status::warning()))->toBeTrue();
        expect($result->notificationMessage)->toContain('low stock');
    });

    it('returns warning when items are out of stock by default', function (): void {
        InventoryLevel::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'quantity_on_hand' => 0,
        ]);

        $result = $this->check->run();

        expect($result->status->equals(Status::warning()))->toBeTrue();
        expect($result->notificationMessage)->toContain('out of stock');
    });

    it('returns failure when items are out of stock and failOnLowStock is true', function (): void {
        InventoryLevel::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'quantity_on_hand' => 0,
        ]);

        $result = $this->check->failOnLowStock()->run();

        expect($result->status->equals(Status::failed()))->toBeTrue();
    });

    it('respects custom threshold', function (): void {
        InventoryLevel::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'quantity_on_hand' => 15,
        ]);

        $result = $this->check->run();
        expect($result->status->equals(Status::ok()))->toBeTrue();

        $check2 = new LowStockCheck;
        $result = $check2->threshold(20)->run();
        expect($result->status->equals(Status::warning()))->toBeTrue();
    });

    it('reports both out of stock and low stock counts', function (): void {
        $item2 = InventoryItem::create(['name' => 'Item 2']);

        InventoryLevel::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'quantity_on_hand' => 0,
        ]);

        InventoryLevel::factory()->create([
            'inventoryable_type' => $item2->getMorphClass(),
            'inventoryable_id' => $item2->getKey(),
            'location_id' => $this->location->id,
            'quantity_on_hand' => 5,
        ]);

        $result = $this->check->run();

        expect($result->notificationMessage)->toContain('out of stock');
        expect($result->notificationMessage)->toContain('low stock');
        expect($result->meta)->toBe([
            'out_of_stock' => 1,
            'low_stock' => 1,
            'threshold' => 10,
        ]);
    });

    it('allows method chaining', function (): void {
        $result = $this->check
            ->threshold(5)
            ->failOnLowStock(true);

        expect($result)->toBeInstanceOf(LowStockCheck::class);
    });

    it('returns success when no inventory exists', function (): void {
        $result = $this->check->run();

        expect($result->status->equals(Status::ok()))->toBeTrue();
    });
});

it('checks sellable stock after reservations rather than physical stock alone', function (): void {
    InventoryLevel::factory()->create([
        'inventoryable_type' => $this->item->getMorphClass(),
        'inventoryable_id' => $this->item->getKey(),
        'location_id' => $this->location->id,
        'quantity_on_hand' => 100,
        'quantity_reserved' => 100,
    ]);

    $result = $this->check->run();

    expect($result->status->equals(Status::warning()))->toBeTrue()
        ->and($result->notificationMessage)->toContain('out of stock');
});

it('fails on low available stock when configured to fail', function (): void {
    InventoryLevel::factory()->create([
        'inventoryable_type' => $this->item->getMorphClass(),
        'inventoryable_id' => $this->item->getKey(),
        'location_id' => $this->location->id,
        'quantity_on_hand' => 100,
        'quantity_reserved' => 95,
    ]);

    $result = $this->check->failOnLowStock()->run();

    expect($result->status->equals(Status::failed()))->toBeTrue()
        ->and($result->notificationMessage)->toContain('low stock')
        ->and($result->meta)->toBe(['low_stock' => 1, 'threshold' => 10]);
});

it('rejects negative stock thresholds', function (): void {
    expect(fn () => $this->check->threshold(-1))->toThrow(InvalidArgumentException::class);
});

it('ignores stock shortages at inactive locations', function (): void {
    $inactive = InventoryLocation::factory()->inactive()->create();

    InventoryLevel::factory()->create([
        'inventoryable_type' => $this->item->getMorphClass(),
        'inventoryable_id' => $this->item->getKey(),
        'location_id' => $inactive->id,
        'quantity_on_hand' => 0,
    ]);

    InventoryLevel::factory()->create([
        'inventoryable_type' => $this->item->getMorphClass(),
        'inventoryable_id' => $this->item->getKey(),
        'location_id' => $this->location->id,
        'quantity_on_hand' => 100,
    ]);

    expect($this->check->run()->status->equals(Status::ok()))->toBeTrue();
});
