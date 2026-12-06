<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Inventory\Fixtures\InventoryItem;
use AIArmada\Inventory\Enums\MovementType;
use AIArmada\Inventory\Exceptions\InsufficientInventoryException;
use AIArmada\Inventory\Features\Stock\Actions\TransferInventory;
use AIArmada\Inventory\Features\Stock\Events\InventoryTransferred;
use AIArmada\Inventory\Features\Stock\Models\InventoryLevel;
use AIArmada\Inventory\Features\Stock\Models\InventoryLocation;
use AIArmada\Inventory\Features\Stock\Models\InventoryMovement;
use Illuminate\Support\Facades\Event;

describe('TransferInventory', function (): void {
    beforeEach(function (): void {
        $this->action = app(TransferInventory::class);
        $this->item = InventoryItem::create(['name' => 'Test Item']);
        $this->fromLocation = InventoryLocation::factory()->create([
            'name' => 'From Location',
            'code' => 'FROM',
        ]);
        $this->toLocation = InventoryLocation::factory()->create([
            'name' => 'To Location',
            'code' => 'TO',
        ]);
    });

    it('rejects malformed and case-equivalent location identifiers', function (): void {
        expect(fn () => $this->action->handle($this->item, 'invalid', $this->toLocation->id, 1))
            ->toThrow(InvalidArgumentException::class, 'Location IDs must be UUIDs')
            ->and(fn () => $this->action->handle($this->item, $this->fromLocation->id, mb_strtoupper($this->fromLocation->id), 1))
            ->toThrow(InvalidArgumentException::class, 'Source and destination locations must be different');
    });

    it('transfers stock, creates the destination level, records one movement and dispatches the event', function (): void {
        Event::fake();

        InventoryLevel::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->fromLocation->id,
            'quantity_on_hand' => 50,
            'quantity_reserved' => 0,
        ]);

        $movement = $this->action->handle(
            $this->item,
            $this->fromLocation->id,
            $this->toLocation->id,
            20,
            'Transfer note',
            '01920000-0000-7000-8000-000000004401'
        );

        expect($movement->getMovementType())->toBe(MovementType::Transfer);
        expect($movement->quantity)->toBe(20);
        expect($movement->from_location_id)->toBe($this->fromLocation->id);
        expect($movement->to_location_id)->toBe($this->toLocation->id);

        $ledger = InventoryMovement::query()->where('inventoryable_id', $this->item->getKey())->sole();
        $fromLevel = InventoryLevel::where('location_id', $this->fromLocation->id)->sole();
        $toLevel = InventoryLevel::where('location_id', $this->toLocation->id)->sole();

        expect($ledger->id)->toBe($movement->id)
            ->and($fromLevel->quantity_on_hand)->toBe(30)
            ->and($toLevel->quantity_on_hand)->toBe(20);

        Event::assertDispatched(InventoryTransferred::class, function (InventoryTransferred $event): bool {
            return $event->inventoryable->is($this->item);
        });
    });

    it('throws exception when insufficient inventory', function (): void {
        InventoryLevel::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->fromLocation->id,
            'quantity_on_hand' => 10,
            'quantity_reserved' => 0,
        ]);

        $this->action->handle($this->item, $this->fromLocation->id, $this->toLocation->id, 50);
    })->throws(InsufficientInventoryException::class);

    it('throws exception when no source level', function (): void {
        $this->action->handle($this->item, $this->fromLocation->id, $this->toLocation->id, 10);
    })->throws(InsufficientInventoryException::class);

    it('considers reserved quantity at source', function (): void {
        InventoryLevel::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->fromLocation->id,
            'quantity_on_hand' => 50,
            'quantity_reserved' => 40,
        ]);

        $this->action->handle($this->item, $this->fromLocation->id, $this->toLocation->id, 20);
    })->throws(InsufficientInventoryException::class);
});
