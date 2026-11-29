<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Inventory\Fixtures\InventoryItem;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Inventory\Features\Reservations\Models\InventoryAllocation;
use AIArmada\Inventory\Features\Reservations\Models\InventoryReservation;
use AIArmada\Inventory\Features\Stock\Models\InventoryLevel;
use AIArmada\Inventory\Features\Stock\Models\InventoryLocation;
use Illuminate\Support\Facades\Artisan;

describe('CleanupExpiredAllocationsCommand', function (): void {
    beforeEach(function (): void {
        $this->item = InventoryItem::create(['name' => 'Test Item']);
        $this->location = InventoryLocation::factory()->create();
        $this->level = InventoryLevel::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'quantity_on_hand' => 100,
            'quantity_reserved' => 10,
        ]);
    });

    it('cleanup command removes expired allocations', function (): void {
        // Create expired allocation
        InventoryAllocation::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'level_id' => $this->level->id,
            'cart_id' => 'cart-expired',
            'quantity' => 5,
            'expires_at' => now()->subHour(),
        ]);

        // Create active allocation
        InventoryAllocation::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'level_id' => $this->level->id,
            'cart_id' => 'cart-active',
            'quantity' => 5,
            'expires_at' => now()->addHour(),
        ]);

        $this->artisan('inventory:cleanup-allocations')
            ->expectsOutput('Cleaning up expired inventory allocations...')
            ->assertSuccessful();

        // Expired should be gone, active should remain
        expect(InventoryAllocation::where('cart_id', 'cart-expired')->exists())->toBeFalse();
        expect(InventoryAllocation::where('cart_id', 'cart-active')->exists())->toBeTrue();
    });

    it('cleanup command dry run shows count', function (): void {
        // Create expired allocations
        InventoryAllocation::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'level_id' => $this->level->id,
            'cart_id' => 'cart-expired-1',
            'quantity' => 5,
            'expires_at' => now()->subHour(),
        ]);
        InventoryAllocation::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'level_id' => $this->level->id,
            'cart_id' => 'cart-expired-2',
            'quantity' => 3,
            'expires_at' => now()->subMinutes(30),
        ]);

        $this->artisan('inventory:cleanup-allocations', ['--dry-run' => true])
            ->expectsOutput('Running in dry-run mode (no changes will be made)')
            ->expectsOutput('Would clean up 2 expired allocations.')
            ->assertSuccessful();

        // Both should still exist since dry run
        expect(InventoryAllocation::where('cart_id', 'cart-expired-1')->exists())->toBeTrue();
        expect(InventoryAllocation::where('cart_id', 'cart-expired-2')->exists())->toBeTrue();
    });

    it('cleanup command handles no expired allocations', function (): void {
        $this->artisan('inventory:cleanup-allocations')
            ->expectsOutput('Cleaning up expired inventory allocations...')
            ->expectsOutput('Cleaned up 0 expired allocations.')
            ->assertSuccessful();
    });
});

it('cleans up reservations for owners without allocation rows', function (): void {
    config()->set('inventory.owner.enabled', true);

    app()->instance(OwnerResolverInterface::class, new class implements OwnerResolverInterface
    {
        public function resolve(): ?RecordReference
        {
            return null;
        }
    });

    $owner = InventoryItem::create(['name' => 'Reservation-only Owner']);

    OwnerContext::withOwner($owner, fn () => InventoryReservation::create([
        'reference' => 'owner-only-reservation',
        'status' => InventoryReservation::STATE_RESERVED,
        'line_snapshot' => [],
        'ttl_seconds' => 900,
        'expires_at' => now()->subMinute(),
    ]));

    $this->artisan('inventory:cleanup-allocations')
        ->expectsOutput('Cleaning up expired inventory allocations...')
        ->assertSuccessful();

    expect(InventoryReservation::query()
        ->withoutOwnerScope()
        ->where('reference', 'owner-only-reservation')
        ->exists())->toBeFalse();
});

it('does not double-process owners in dry-run output', function (): void {
    config()->set('inventory.owner.enabled', true);

    app()->instance(OwnerResolverInterface::class, new class implements OwnerResolverInterface
    {
        public function resolve(): ?RecordReference
        {
            return null;
        }
    });

    $owner = InventoryItem::create(['name' => 'Dry-run Owner']);

    OwnerContext::withOwner($owner, fn () => InventoryReservation::create([
        'reference' => 'dry-run-reservation',
        'status' => InventoryReservation::STATE_RESERVED,
        'line_snapshot' => [],
        'ttl_seconds' => 900,
        'expires_at' => now()->subMinute(),
    ]));

    $exitCode = Artisan::call('inventory:cleanup-allocations', ['--dry-run' => true]);
    $output = Artisan::output();

    expect($exitCode)->toBe(0)
        ->and(mb_substr_count($output, 'Would clean up 0 expired allocations.'))->toBe(1)
        ->and(mb_substr_count($output, 'Would clean up 1 expired reservations.'))->toBe(1);
});
