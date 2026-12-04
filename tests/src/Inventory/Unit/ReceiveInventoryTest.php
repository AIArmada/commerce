<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Inventory\Fixtures\InventoryItem;
use AIArmada\Inventory\Enums\MovementType;
use AIArmada\Inventory\Features\Stock\Actions\ReceiveInventory;
use AIArmada\Inventory\Features\Stock\Events\InventoryReceived;
use AIArmada\Inventory\Features\Stock\Models\InventoryLocation;
use Illuminate\Support\Facades\Event;

describe('ReceiveInventory', function (): void {
    beforeEach(function (): void {
        $this->action = app(ReceiveInventory::class);
        $this->item = InventoryItem::create(['name' => 'Test Item']);
        $this->location = InventoryLocation::factory()->create([
            'name' => 'Test Location',
            'code' => 'TEST',
        ]);
    });

    it('receives inventory and creates movement', function (): void {
        Event::fake();

        $movement = $this->action->handle($this->item, $this->location->id, 10, 'restock', 'Test note', '018f0000-0000-7000-8000-000000000620');

        expect($movement->getMovementType())->toBe(MovementType::Receipt);
        expect($movement->quantity)->toBe(10);
        expect($movement->reason)->toBe('restock');
        expect($movement->note)->toBe('Test note');
        expect($movement->user_id)->toBe('018f0000-0000-7000-8000-000000000620');

        Event::assertDispatched(InventoryReceived::class);
    });

    it('creates inventory level if not exists', function (): void {
        $this->action->handle($this->item, $this->location->id, 5);

        $level = $this->item->inventoryLevels()->where('location_id', $this->location->id)->first();
        expect($level)->not->toBeNull();
        expect($level->quantity_on_hand)->toBe(5);
    });

    it('updates existing inventory level', function (): void {
        $this->action->handle($this->item, $this->location->id, 5);

        $this->action->handle($this->item, $this->location->id, 3);

        $level = $this->item->inventoryLevels()->where('location_id', $this->location->id)->first();
        expect($level->quantity_on_hand)->toBe(8);
    });
});
