<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Inventory\Fixtures\InventoryItem;
use AIArmada\Inventory\Enums\SerialCondition;
use AIArmada\Inventory\Features\Stock\Models\InventoryLocation;
use AIArmada\Inventory\Features\Traceability\Models\InventoryBatch;
use AIArmada\Inventory\Features\Traceability\Models\InventorySerial;
use AIArmada\Inventory\Features\Traceability\Models\InventorySerialHistory;
use AIArmada\Inventory\Features\Traceability\States\Available;
use AIArmada\Inventory\Features\Traceability\States\Reserved;
use AIArmada\Inventory\Features\Traceability\States\SerialStatus;
use AIArmada\Inventory\Features\Traceability\States\Sold;
use Carbon\CarbonImmutable;

describe('InventorySerial', function (): void {
    beforeEach(function (): void {
        $this->item = InventoryItem::create(['name' => 'Test Item']);
        $this->location = InventoryLocation::factory()->create();
    });

    it('persists serial identity, relationships, status and condition', function (): void {
        $serial = InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'serial_number' => 'SN-12345',
            'location_id' => $this->location->id,
            'status' => SerialStatus::normalize(Available::class),
            'condition' => SerialCondition::New->value,
        ]);

        expect($serial)->toBeInstanceOf(InventorySerial::class);
        expect($serial->serial_number)->toBe('SN-12345');
        expect($serial->inventoryable)->not->toBeNull();
        expect($serial->inventoryable->id)->toBe($this->item->id);
        expect($serial->location)->not->toBeNull();
        expect($serial->location->id)->toBe($this->location->id);
        expect($serial->getStatusEnum())->toBeInstanceOf(Available::class);
        expect($serial->getConditionEnum())->toBe(SerialCondition::New);
    });

    it('batch relationship', function (): void {
        $batch = InventoryBatch::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
        ]);

        $serial = InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'batch_id' => $batch->id,
        ]);

        expect($serial->batch)->not->toBeNull();
        expect($serial->batch->id)->toBe($batch->id);
    });

    it('is warranty active returns true when future', function (): void {
        $serial = InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'warranty_expires_at' => now()->addYear(),
        ]);

        expect($serial->is_warranty_active)->toBeTrue();
        expect($serial->isUnderWarranty())->toBeTrue();
    });

    it('is warranty active returns false when past', function (): void {
        $serial = InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'warranty_expires_at' => now()->subDay(),
        ]);

        expect($serial->is_warranty_active)->toBeFalse();
    });

    it('is warranty active returns false when null', function (): void {
        $serial = InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'warranty_expires_at' => null,
        ]);

        expect($serial->is_warranty_active)->toBeFalse();
        expect($serial->days_until_warranty_expires)->toBeNull();
    });

    it('days until warranty expires', function (): void {
        $serial = InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'warranty_expires_at' => now()->addDays(30),
        ]);

        expect($serial->days_until_warranty_expires)->toBeGreaterThanOrEqual(29);
        expect($serial->days_until_warranty_expires)->toBeLessThanOrEqual(30);
    });

    it('warranty days remaining method', function (): void {
        $serial = InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'warranty_expires_at' => now()->addDays(45),
        ]);

        expect($serial->warrantyDaysRemaining())->toBeGreaterThanOrEqual(44);
        expect($serial->warrantyDaysRemaining())->toBeLessThanOrEqual(45);
    });

    it('is available', function (): void {
        $available = InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'status' => SerialStatus::normalize(Available::class),
            'condition' => SerialCondition::New->value,
        ]);

        $sold = InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'status' => SerialStatus::normalize(Sold::class),
            'condition' => SerialCondition::New->value,
        ]);

        expect($available->isAvailable())->toBeTrue();
        expect($sold->isAvailable())->toBeFalse();
    });

    it('scope in stock', function (): void {
        InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'status' => SerialStatus::normalize(Available::class),
        ]);
        InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'status' => SerialStatus::normalize(Reserved::class),
        ]);
        InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'status' => SerialStatus::normalize(Sold::class),
        ]);

        $inStock = InventorySerial::inStock()->get();

        expect($inStock)->toHaveCount(2);
        expect(InventorySerial::withStatus(Available::class)->get())->toHaveCount(1);
        expect(InventorySerial::available()->get())->toHaveCount(1);
    });

    it('scope at location', function (): void {
        $location2 = InventoryLocation::factory()->create();

        InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
        ]);
        InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $location2->id,
        ]);

        $atLocation = InventorySerial::atLocation($this->location->id)->get();

        expect($atLocation)->toHaveCount(1);
    });

    it('scope with condition', function (): void {
        InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'condition' => SerialCondition::New->value,
        ]);
        InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'condition' => SerialCondition::Used->value,
        ]);

        $newCondition = InventorySerial::withCondition(SerialCondition::New)->get();

        expect($newCondition)->toHaveCount(1);
    });

    it('scope sellable', function (): void {
        InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'status' => SerialStatus::normalize(Available::class),
            'condition' => SerialCondition::New->value,
        ]);
        InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'status' => SerialStatus::normalize(Available::class),
            'condition' => SerialCondition::Damaged->value,
        ]);

        $sellable = InventorySerial::sellable()->get();

        expect($sellable)->toHaveCount(1);
    });

    it('scope under warranty', function (): void {
        InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'warranty_expires_at' => now()->addYear(),
        ]);
        InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'warranty_expires_at' => now()->subDay(),
        ]);

        $underWarranty = InventorySerial::underWarranty()->get();

        expect($underWarranty)->toHaveCount(1);
    });

    it('scope warranty expiring soon', function (): void {
        InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'warranty_expires_at' => now()->addDays(15),
        ]);
        InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'warranty_expires_at' => now()->addDays(60),
        ]);

        $expiringSoon = InventorySerial::warrantyExpiringSoon(30)->get();

        expect($expiringSoon)->toHaveCount(1);
    });

    it('rejects direct serial deletion when history exists', function (): void {
        $serial = InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
        ]);

        $history = InventorySerialHistory::create([
            'serial_id' => $serial->id,
            'event_type' => 'received',
            'occurred_at' => now(),
        ]);
        $historyId = $history->id;

        expect($serial->delete())->toBeFalse()
            ->and(InventorySerialHistory::find($historyId))->not->toBeNull()
            ->and($serial->fresh())->not->toBeNull();
    });

    it('casts are correct', function (): void {
        $serial = InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'unit_cost_minor' => 5000,
            'warranty_expires_at' => now()->addYear(),
            'metadata' => ['key' => 'value'],
        ]);

        expect($serial->unit_cost_minor)->toBeInt();
        expect($serial->warranty_expires_at)->toBeInstanceOf(CarbonImmutable::class);
        expect($serial->metadata)->toBeArray();
    });

    it('transition to changes status', function (): void {
        $serial = InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'status' => SerialStatus::normalize(Available::class),
        ]);

        expect($serial->canTransitionTo(Reserved::class))->toBeTrue();

        $result = $serial->transitionStatusTo(Reserved::class);

        expect($result)->toBe($serial);
        expect($serial->fresh()->status)->toBeInstanceOf(Reserved::class);
    });

    it('transition to throws on invalid transition', function (): void {
        $serial = InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'status' => SerialStatus::normalize(Sold::class),
        ]);

        expect(fn () => $serial->transitionStatusTo(Available::class))
            ->toThrow(InvalidArgumentException::class);
    });

});
