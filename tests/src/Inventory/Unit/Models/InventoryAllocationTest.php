<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Inventory\Fixtures\InventoryItem;
use AIArmada\Inventory\Features\Reservations\Models\InventoryAllocation;
use AIArmada\Inventory\Features\Reservations\Persistence\InventoryAllocationService;
use AIArmada\Inventory\Features\Stock\Models\InventoryLevel;
use AIArmada\Inventory\Features\Stock\Models\InventoryLocation;
use AIArmada\Inventory\Features\Traceability\Models\InventoryBatch;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;

describe('InventoryAllocation', function (): void {
    beforeEach(function (): void {
        $this->item = InventoryItem::create(['name' => 'Test Item']);
        $this->location = InventoryLocation::factory()->create();
        $this->level = InventoryLevel::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'quantity_on_hand' => 100,
            'quantity_reserved' => 0,
        ]);
    });

    it('persists allocation fields, casts, and related stock identities', function (): void {
        $allocation = InventoryAllocation::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'level_id' => $this->level->id,
            'cart_id' => 'cart-123',
            'quantity' => 10,
            'expires_at' => now()->addHour(),
        ]);

        $allocation->refresh();

        expect($allocation)->toBeInstanceOf(InventoryAllocation::class)
            ->and($allocation->cart_id)->toBe('cart-123')
            ->and($allocation->quantity)->toBe(10)
            ->and($allocation->expires_at)->toBeInstanceOf(CarbonImmutable::class)
            ->and($allocation->location?->id)->toBe($this->location->id)
            ->and($allocation->level?->id)->toBe($this->level->id)
            ->and($allocation->inventoryable?->id)->toBe($this->item->id);
    });

    it('rejects an allocation referencing a different inventory identity even without tenancy', function (): void {
        config()->set('inventory.owner.enabled', false);
        $other = InventoryItem::create(['name' => 'Different SKU']);

        expect(fn () => InventoryAllocation::factory()->create([
            'inventoryable_type' => $other->getMorphClass(),
            'inventoryable_id' => $other->getKey(),
            'location_id' => $this->location->id,
            'level_id' => $this->level->id,
        ]))->toThrow(AuthorizationException::class, 'writable stock level');
    });

    it('rejects a batch belonging to a different item at the same location', function (): void {
        config()->set('inventory.owner.enabled', false);
        $other = InventoryItem::create(['name' => 'Different batch SKU']);
        $batch = InventoryBatch::factory()->create([
            'inventoryable_type' => $other->getMorphClass(),
            'inventoryable_id' => $other->getKey(),
            'location_id' => $this->location->id,
        ]);

        expect(fn () => InventoryAllocation::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'level_id' => $this->level->id,
            'batch_id' => $batch->id,
        ]))->toThrow(AuthorizationException::class, 'writable batch');
    });

    it('scope for cart', function (): void {
        InventoryAllocation::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'level_id' => $this->level->id,
            'cart_id' => 'cart-A',
            'expires_at' => now()->addHour(),
        ]);
        InventoryAllocation::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'level_id' => $this->level->id,
            'cart_id' => 'cart-B',
            'expires_at' => now()->addHour(),
        ]);

        $allocations = InventoryAllocation::forCart('cart-A')->get();

        expect($allocations)->toHaveCount(1);
        expect($allocations->first()->cart_id)->toBe('cart-A');
    });

    it('selects active and expired allocations and checks their expiry predicates', function (): void {
        $expired = InventoryAllocation::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'level_id' => $this->level->id,
            'cart_id' => 'cart-1',
            'expires_at' => CarbonImmutable::now()->subHour(),
        ]);
        $active = InventoryAllocation::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'level_id' => $this->level->id,
            'cart_id' => 'cart-2',
            'expires_at' => CarbonImmutable::now()->addHour(),
        ]);

        expect(InventoryAllocation::expired()->pluck('id')->all())->toBe([$expired->id])
            ->and(InventoryAllocation::active()->pluck('id')->all())->toBe([$active->id])
            ->and($expired->isExpired())->toBeTrue()
            ->and($expired->isActive())->toBeFalse()
            ->and($active->isExpired())->toBeFalse()
            ->and($active->isActive())->toBeTrue();
    });

    it('scope at location', function (): void {
        $location2 = InventoryLocation::factory()->create();
        $level2 = InventoryLevel::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $location2->id,
        ]);

        InventoryAllocation::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'level_id' => $this->level->id,
            'cart_id' => 'cart-1',
            'expires_at' => now()->addHour(),
        ]);
        InventoryAllocation::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $location2->id,
            'level_id' => $level2->id,
            'cart_id' => 'cart-2',
            'expires_at' => now()->addHour(),
        ]);

        $atLocation = InventoryAllocation::atLocation($this->location->id)->get();

        expect($atLocation)->toHaveCount(1);
        expect($atLocation->first()->cart_id)->toBe('cart-1');
    });

    it('extend updates expires at', function (): void {
        $allocation = InventoryAllocation::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'level_id' => $this->level->id,
            'cart_id' => 'cart-1',
            'expires_at' => CarbonImmutable::now()->addMinutes(5),
        ]);

        expect(app(InventoryAllocationService::class)->extendAllocations('cart-1', 120))->toBe(1);

        $allocation->refresh();
        expect($allocation->expires_at->isAfter(now()->addMinutes(110)))->toBeTrue();
    });
});
