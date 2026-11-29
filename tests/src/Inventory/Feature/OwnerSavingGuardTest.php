<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Inventory\Fixtures\InventoryItem;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Inventory\Features\Backorders\Models\InventoryBackorder;
use AIArmada\Inventory\Features\Stock\Models\InventoryLocation;
use AIArmada\Inventory\Features\Valuation\Models\InventoryValuationSnapshot;
use Illuminate\Auth\Access\AuthorizationException;

beforeEach(function (): void {
    config()->set('inventory.owner.enabled', true);
    config()->set('inventory.owner.include_global', true);
    config()->set('inventory.owner.auto_assign_on_create', true);
});

it('rejects tenant writes that would create global backorders through a visible global location', function (): void {
    $owner = InventoryItem::create(['name' => 'Tenant']);
    $globalLocation = OwnerContext::withOwner(null, fn (): InventoryLocation => InventoryLocation::factory()->create([
        'code' => 'GLOBAL-LOCATION',
    ]));

    expect(fn () => OwnerContext::withOwner($owner, fn (): InventoryBackorder => InventoryBackorder::factory()
        ->forLocation($globalLocation)
        ->create()))
        ->toThrow(AuthorizationException::class);

    expect(InventoryBackorder::query()->withoutOwnerScope()->count())->toBe(0);
});

it('rejects valuation snapshots against another tenant location while allowing unlocated snapshots', function (): void {
    $ownerA = InventoryItem::create(['name' => 'Snapshot Owner A']);
    $ownerB = InventoryItem::create(['name' => 'Snapshot Owner B']);

    $locationB = OwnerContext::withOwner($ownerB, fn (): InventoryLocation => InventoryLocation::factory()->create([
        'code' => 'SNAPSHOT-B',
    ]));

    expect(fn () => OwnerContext::withOwner($ownerA, fn (): InventoryValuationSnapshot => InventoryValuationSnapshot::factory()->create([
        'location_id' => $locationB->id,
    ])))->toThrow(AuthorizationException::class);

    $snapshot = OwnerContext::withOwner($ownerA, fn (): InventoryValuationSnapshot => InventoryValuationSnapshot::factory()->create([
        'location_id' => null,
    ]));

    expect($snapshot->owner_type)->toBe($ownerA->getMorphClass())
        ->and((string) $snapshot->owner_id)->toBe((string) $ownerA->getKey());
});
