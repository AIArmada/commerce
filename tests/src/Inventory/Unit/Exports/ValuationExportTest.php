<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Inventory\Fixtures\InventoryItem;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Inventory\Contracts\ExportableInterface;
use AIArmada\Inventory\Enums\CostingMethod;
use AIArmada\Inventory\Features\Reporting\Queries\ValuationExport;
use AIArmada\Inventory\Features\Stock\Models\InventoryLocation;
use AIArmada\Inventory\Features\Valuation\Models\InventoryValuationSnapshot;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->location = InventoryLocation::factory()->create(['name' => 'Test Location']);
});

describe('ValuationExport', function (): void {
    it('implements ExportableInterface', function (): void {
        $export = new ValuationExport;
        expect($export)->toBeInstanceOf(ExportableInterface::class);
    });

    it('generates filename with date', function (): void {
        $export = new ValuationExport;
        $filename = $export->getFilename();

        expect($filename)->toStartWith('valuation-');
        expect($filename)->toContain(CarbonImmutable::now()->format('Y-m-d'));
    });

    it('exports valuation snapshots within date range', function (): void {
        $now = CarbonImmutable::now();

        // Snapshot within range
        InventoryValuationSnapshot::factory()->create([
            'location_id' => $this->location->id,
            'costing_method' => CostingMethod::Fifo,
            'snapshot_date' => $now->subDays(5),
            'sku_count' => 10,
            'total_quantity' => 100,
            'total_value_minor' => 10000,
            'average_unit_cost_minor' => 100,
        ]);

        // Snapshot outside range
        InventoryValuationSnapshot::factory()->create([
            'location_id' => $this->location->id,
            'costing_method' => CostingMethod::Fifo,
            'snapshot_date' => $now->subMonths(15),
            'sku_count' => 5,
            'total_quantity' => 50,
            'total_value_minor' => 5000,
        ]);

        $export = new ValuationExport(
            startDate: $now->subMonth(),
            endDate: $now,
        );

        $rows = iterator_to_array($export->getRows());

        expect($rows)->toHaveCount(1);
        expect($rows[0][3])->toBe(10); // SKU Count
    });

    it('converts minor values to major currency', function (): void {
        InventoryValuationSnapshot::factory()->create([
            'location_id' => $this->location->id,
            'costing_method' => CostingMethod::WeightedAverage,
            'snapshot_date' => CarbonImmutable::now(),
            'total_value_minor' => 12345,
            'average_unit_cost_minor' => 678,
            'variance_from_previous_minor' => 100,
        ]);

        $export = new ValuationExport;
        $rows = iterator_to_array($export->getRows());

        expect($rows[0][5])->toBe(123.45); // Total Value (12345 / 100)
        expect($rows[0][6])->toBe(6.78); // Average Unit Cost (678 / 100)
        expect($rows[0][8])->toBe(1); // Variance (100 / 100) - integer division
    });

    it('handles null variance gracefully', function (): void {
        InventoryValuationSnapshot::factory()->create([
            'location_id' => $this->location->id,
            'costing_method' => CostingMethod::Lifo,
            'snapshot_date' => CarbonImmutable::now(),
            'total_value_minor' => 10000,
            'average_unit_cost_minor' => 100,
            'variance_from_previous_minor' => null,
        ]);

        $export = new ValuationExport;
        $rows = iterator_to_array($export->getRows());

        expect($rows[0][8])->toBeNull();
    });

    it('displays costing method label', function (): void {
        InventoryValuationSnapshot::factory()->create([
            'location_id' => $this->location->id,
            'costing_method' => CostingMethod::Fifo,
            'snapshot_date' => CarbonImmutable::now(),
        ]);

        $export = new ValuationExport;
        $rows = iterator_to_array($export->getRows());

        expect($rows[0][1])->toBe(CostingMethod::Fifo->label());
    });

    it('displays location name', function (): void {
        InventoryValuationSnapshot::factory()->create([
            'location_id' => $this->location->id,
            'costing_method' => CostingMethod::WeightedAverage,
            'snapshot_date' => CarbonImmutable::now(),
        ]);

        $export = new ValuationExport;
        $rows = iterator_to_array($export->getRows());

        expect($rows[0][2])->toBe($this->location->name);
    });

    it('uses default date range of 12 months when not specified', function (): void {
        // Snapshot from 6 months ago - should be included
        InventoryValuationSnapshot::factory()->create([
            'location_id' => $this->location->id,
            'costing_method' => CostingMethod::Standard,
            'snapshot_date' => CarbonImmutable::now()->subMonths(6),
        ]);

        // Snapshot from 18 months ago - should be excluded
        InventoryValuationSnapshot::factory()->create([
            'location_id' => $this->location->id,
            'costing_method' => CostingMethod::Standard,
            'snapshot_date' => CarbonImmutable::now()->subMonths(18),
        ]);

        $export = new ValuationExport;
        $rows = iterator_to_array($export->getRows());

        expect($rows)->toHaveCount(1);
    });

    it('includes all snapshot details', function (): void {
        $snapshotDate = CarbonImmutable::now()->startOfDay();

        InventoryValuationSnapshot::factory()->create([
            'location_id' => $this->location->id,
            'costing_method' => CostingMethod::Fifo,
            'snapshot_date' => $snapshotDate,
            'sku_count' => 15,
            'total_quantity' => 500,
            'total_value_minor' => 75000,
            'average_unit_cost_minor' => 150,
            'currency' => 'USD',
            'variance_from_previous_minor' => -500,
        ]);

        $export = new ValuationExport;
        $rows = iterator_to_array($export->getRows());

        expect($rows[0][0])->toBe($snapshotDate->format('Y-m-d')); // Snapshot Date
        expect($rows[0][1])->toBe(CostingMethod::Fifo->label()); // Costing Method
        expect($rows[0][2])->toBe($this->location->name); // Location
        expect($rows[0][3])->toBe(15); // SKU Count
        expect($rows[0][4])->toBe(500); // Total Quantity
        expect($rows[0][5])->toBe(750); // Total Value (75000 / 100)
        expect($rows[0][6])->toBeFloat(); // Average Unit Cost
        expect($rows[0][7])->toBe('USD'); // Currency
        expect($rows[0][8])->toBe(-5); // Variance (-500 / 100)
    });

    it('orders snapshots by date descending', function (): void {
        $now = CarbonImmutable::now();

        InventoryValuationSnapshot::factory()->create([
            'location_id' => $this->location->id,
            'costing_method' => CostingMethod::Fifo,
            'snapshot_date' => $now->subDays(10),
            'sku_count' => 5,
        ]);

        InventoryValuationSnapshot::factory()->create([
            'location_id' => $this->location->id,
            'costing_method' => CostingMethod::Fifo,
            'snapshot_date' => $now->subDays(5),
            'sku_count' => 10,
        ]);

        InventoryValuationSnapshot::factory()->create([
            'location_id' => $this->location->id,
            'costing_method' => CostingMethod::Fifo,
            'snapshot_date' => $now->subDays(15),
            'sku_count' => 3,
        ]);

        $export = new ValuationExport;
        $rows = iterator_to_array($export->getRows());

        expect($rows)->toHaveCount(3);
        expect($rows[0][3])->toBe(10); // Most recent first (5 days ago)
        expect($rows[1][3])->toBe(5); // 10 days ago
        expect($rows[2][3])->toBe(3); // 15 days ago
    });
});

it('includes both boundary dates regardless of the supplied time of day', function (): void {
    $start = CarbonImmutable::parse('2025-03-01 15:00:00');
    $end = CarbonImmutable::parse('2025-03-02 01:00:00');

    foreach (['2025-02-28', '2025-03-01', '2025-03-02', '2025-03-03'] as $date) {
        InventoryValuationSnapshot::factory()->create([
            'location_id' => $this->location->id,
            'costing_method' => CostingMethod::Fifo,
            'snapshot_date' => CarbonImmutable::parse($date),
        ]);
    }

    $rows = iterator_to_array((new ValuationExport($start, $end))->getRows());

    expect(array_column($rows, 0))->toBe(['2025-03-02', '2025-03-01']);
});

it('exports the current owner all-location snapshot without exposing other owners', function (): void {
    config()->set('inventory.owner.enabled', true);
    config()->set('inventory.owner.include_global', false);

    $ownerA = InventoryItem::create(['name' => 'Valuation owner A']);
    $ownerB = InventoryItem::create(['name' => 'Valuation owner B']);

    foreach ([[$ownerA, 11], [$ownerB, 22], [null, 33]] as [$owner, $skuCount]) {
        OwnerContext::withOwner($owner, function () use ($owner, $skuCount): void {
            InventoryValuationSnapshot::factory()->create([
                'owner_type' => $owner?->getMorphClass(),
                'owner_id' => $owner?->getKey(),
                'location_id' => null,
                'snapshot_date' => CarbonImmutable::now(),
                'sku_count' => $skuCount,
            ]);
        });
    }

    OwnerContext::withOwner($ownerA, function (): void {
        $rows = iterator_to_array((new ValuationExport)->getRows());

        expect($rows)->toHaveCount(1)
            ->and($rows[0][2])->toBe('All Locations')
            ->and($rows[0][3])->toBe(11);
    });
});

it('excludes snapshots linked to a location outside the current owner scope', function (): void {
    config(['inventory.owner.enabled' => true, 'inventory.owner.include_global' => false]);

    $ownerA = InventoryItem::create(['name' => 'Snapshot owner A']);
    $ownerB = InventoryItem::create(['name' => 'Snapshot owner B']);
    $otherLocation = OwnerContext::withOwner($ownerB, fn (): InventoryLocation => InventoryLocation::factory()->create());

    OwnerContext::withOwner($ownerA, function () use ($otherLocation): void {
        $location = InventoryLocation::factory()->create();
        $snapshot = InventoryValuationSnapshot::factory()->create([
            'location_id' => $location->id,
            'snapshot_date' => CarbonImmutable::now(),
            'sku_count' => 11,
        ]);

        DB::table($snapshot->getTable())->insert(array_replace($snapshot->getAttributes(), [
            'id' => (string) Str::uuid(),
            'location_id' => $otherLocation->id,
            'sku_count' => 99,
        ]));

        $rows = iterator_to_array((new ValuationExport)->getRows());

        expect($rows)->toHaveCount(1)
            ->and($rows[0][2])->toBe($location->name)
            ->and($rows[0][3])->toBe(11);
    });
});
