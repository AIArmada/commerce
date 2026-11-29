<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Inventory\Fixtures\InventoryItem;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Inventory\Features\Backorders\Models\InventoryBackorder;
use AIArmada\Inventory\Features\Replenishment\Models\InventoryDemandHistory;
use AIArmada\Inventory\Features\Replenishment\Models\InventoryReorderSuggestion;
use AIArmada\Inventory\Features\Replenishment\Models\InventorySupplierLeadtime;
use AIArmada\Inventory\Features\Stock\Models\InventoryLocation;
use AIArmada\Inventory\Features\Traceability\Models\InventorySerial;
use AIArmada\Inventory\Features\Valuation\Models\InventoryCostLayer;
use AIArmada\Inventory\Features\Valuation\Models\InventoryStandardCost;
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

it('blocks unowned records from a tenant when auto-assignment is disabled', function (string $modelClass, array $attributes): void {
    config()->set('inventory.owner.auto_assign_on_create', false);

    $owner = InventoryItem::create(['name' => 'Tenant']);

    expect(fn () => OwnerContext::withOwner($owner, fn () => $modelClass::factory()->create($attributes)))
        ->toThrow(AuthorizationException::class);

    expect($modelClass::query()->withoutOwnerScope()->count())->toBe(0);
})->with([
    'backorder' => [InventoryBackorder::class, ['location_id' => null]],
    'demand history' => [InventoryDemandHistory::class, []],
    'reorder suggestion' => [InventoryReorderSuggestion::class, []],
    'serial' => [InventorySerial::class, ['location_id' => null, 'batch_id' => null]],
    'cost layer' => [InventoryCostLayer::class, []],
    'standard cost' => [InventoryStandardCost::class, []],
    'valuation snapshot' => [InventoryValuationSnapshot::class, []],
]);

it('allows records owned through a writable tenant relation when auto-assignment is disabled', function (): void {
    $owner = InventoryItem::create(['name' => 'Tenant']);

    $location = OwnerContext::withOwner($owner, fn (): InventoryLocation => InventoryLocation::factory()->create());

    config()->set('inventory.owner.auto_assign_on_create', false);

    $backorder = OwnerContext::withOwner($owner, fn (): InventoryBackorder => InventoryBackorder::factory()
        ->forLocation($location)
        ->create());

    expect($backorder->owner_type)->toBe($owner->getMorphClass())
        ->and((string) $backorder->owner_id)->toBe((string) $owner->getKey());
});

it('rejects supplier leadtimes referencing a global inventoryable when global records are not included', function (): void {
    $owner = InventoryItem::create(['name' => 'Tenant']);
    $item = InventoryItem::create(['name' => 'Global Item']);

    config()->set('inventory.owner.include_global', false);
    config()->set('inventory.owner.auto_assign_on_create', false);

    expect(fn () => OwnerContext::withOwner($owner, fn () => InventorySupplierLeadtime::factory()
        ->forModel($item)
        ->create()))
        ->toThrow(AuthorizationException::class);

    expect(InventorySupplierLeadtime::query()->withoutOwnerScope()->count())->toBe(0);
});

it('allows a global supplier leadtime for a global inventoryable when global records are included', function (): void {
    $owner = InventoryItem::create(['name' => 'Tenant']);
    $item = InventoryItem::create(['name' => 'Global Item']);

    config()->set('inventory.owner.include_global', true);
    config()->set('inventory.owner.auto_assign_on_create', false);

    $leadtime = OwnerContext::withOwner($owner, fn (): InventorySupplierLeadtime => InventorySupplierLeadtime::factory()
        ->forModel($item)
        ->create());

    expect($leadtime->isGlobal())->toBeTrue();
});
