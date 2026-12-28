<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Inventory\Fixtures\InventoryItem;
use AIArmada\Inventory\Enums\CostingMethod;
use AIArmada\Inventory\Features\Stock\Api\StockBalances;
use AIArmada\Inventory\Features\Stock\Models\InventoryLevel;
use AIArmada\Inventory\Features\Stock\Models\InventoryLocation;
use AIArmada\Inventory\Features\Valuation\Models\InventoryCostLayer;
use AIArmada\Inventory\Features\Valuation\Models\InventoryStandardCost;
use AIArmada\Inventory\Features\Valuation\Models\InventoryValuationSnapshot;
use AIArmada\Inventory\Features\Valuation\Persistence\FifoCostService;
use AIArmada\Inventory\Features\Valuation\Persistence\StandardCostService;
use AIArmada\Inventory\Features\Valuation\Persistence\ValuationService;
use AIArmada\Inventory\Features\Valuation\Queries\InventoryValuesQuery;
use AIArmada\Inventory\Features\Valuation\Queries\StandardStockValuesQuery;
use Carbon\CarbonImmutable;

beforeEach(function (): void {
    $this->location = InventoryLocation::factory()->create(['is_active' => true]);
    $this->product = InventoryItem::create(['name' => 'Test Product']);
    $this->service = app(ValuationService::class);
});

it('returns each stock identity once even when requested across multiple batches', function (): void {
    $identity = [
        'inventoryable_type' => $this->product->getMorphClass(),
        'inventoryable_id' => (string) $this->product->getKey(),
        'location_id' => $this->location->id,
    ];

    InventoryLevel::factory()->create([
        ...$identity,
        'quantity_on_hand' => 10,
        'quantity_reserved' => 0,
    ]);
    InventoryStandardCost::factory()->create([
        'inventoryable_type' => $identity['inventoryable_type'],
        'inventoryable_id' => $identity['inventoryable_id'],
        'standard_cost_minor' => 250,
        'currency' => 'MYR',
        'effective_from' => now()->subDay(),
        'effective_to' => null,
    ]);

    $requests = array_fill(0, 201, $identity);
    $balances = iterator_to_array(app(StockBalances::class)->rows($requests), false);
    $values = iterator_to_array(app(StandardStockValuesQuery::class)->rows('MYR', $requests), false);

    expect($balances)->toHaveCount(1)
        ->and($balances[0]['quantity'])->toBe(10)
        ->and($values)->toHaveCount(1)
        ->and($values[0]['total_value'])->toBe(2500)
        ->and(iterator_to_array(app(StockBalances::class)->rows([]), false))->toBe([]);
});

describe('calculateValuation', function (): void {
    it('uses FIFO method when specified', function (): void {
        InventoryCostLayer::factory()->create([
            'inventoryable_type' => $this->product->getMorphClass(),
            'inventoryable_id' => $this->product->id,
            'location_id' => $this->location->id,
            'costing_method' => CostingMethod::Fifo,
            'quantity' => 100,
            'remaining_quantity' => 100,
            'unit_cost_minor' => 1000,
        ]);

        $result = $this->service->calculateValuation($this->product, CostingMethod::Fifo);

        expect($result['quantity'])->toBe(100);
        expect($result['value'])->toBe(100000);
        expect($result['average_cost'])->toBe(1000);
    });

    it('uses weighted average method when specified', function (): void {
        InventoryCostLayer::factory()->create([
            'inventoryable_type' => $this->product->getMorphClass(),
            'inventoryable_id' => $this->product->id,
            'location_id' => $this->location->id,
            'costing_method' => CostingMethod::WeightedAverage,
            'quantity' => 50,
            'remaining_quantity' => 50,
            'unit_cost_minor' => 2000,
        ]);

        $result = $this->service->calculateValuation($this->product, CostingMethod::WeightedAverage);

        expect($result['quantity'])->toBe(50);
        expect($result['value'])->toBe(100000);
    });

    it('filters by location when provided', function (): void {
        $otherLocation = InventoryLocation::factory()->create();

        InventoryCostLayer::factory()->create([
            'inventoryable_type' => $this->product->getMorphClass(),
            'inventoryable_id' => $this->product->id,
            'location_id' => $this->location->id,
            'costing_method' => CostingMethod::Fifo,
            'quantity' => 50,
            'remaining_quantity' => 50,
            'unit_cost_minor' => 1000,
        ]);

        InventoryCostLayer::factory()->create([
            'inventoryable_type' => $this->product->getMorphClass(),
            'inventoryable_id' => $this->product->id,
            'location_id' => $otherLocation->id,
            'costing_method' => CostingMethod::Fifo,
            'quantity' => 100,
            'remaining_quantity' => 100,
            'unit_cost_minor' => 2000,
        ]);

        $result = $this->service->calculateValuation($this->product, CostingMethod::Fifo, $this->location->id);

        expect($result['quantity'])->toBe(50);
        expect($result['value'])->toBe(50000);
    });
});

describe('getLocationValuation', function (): void {
    it('calculates total valuation for a location', function (): void {
        $product2 = InventoryItem::create(['name' => 'Test Product 2']);

        InventoryCostLayer::factory()->create([
            'inventoryable_type' => $this->product->getMorphClass(),
            'inventoryable_id' => $this->product->id,
            'location_id' => $this->location->id,
            'costing_method' => CostingMethod::Fifo,
            'quantity' => 50,
            'remaining_quantity' => 50,
            'unit_cost_minor' => 1000,
        ]);

        InventoryCostLayer::factory()->create([
            'inventoryable_type' => $product2->getMorphClass(),
            'inventoryable_id' => $product2->id,
            'location_id' => $this->location->id,
            'costing_method' => CostingMethod::Fifo,
            'quantity' => 30,
            'remaining_quantity' => 30,
            'unit_cost_minor' => 2000,
        ]);

        $result = $this->service->getLocationValuation($this->location->id, CostingMethod::Fifo);

        expect($result['total_quantity'])->toBe(80);
        expect($result['total_value'])->toBe(110000);
        expect($result['sku_count'])->toBe(2);
    });
});

describe('getTotalValuation', function (): void {
    it('counts unpriced standard-cost stock consistently in product and aggregate valuation', function (): void {
        InventoryLevel::factory()->create([
            'inventoryable_type' => $this->product->getMorphClass(),
            'inventoryable_id' => $this->product->getKey(),
            'location_id' => $this->location->id,
            'quantity_on_hand' => 10,
            'quantity_reserved' => 0,
        ]);

        expect($this->service->calculateValuation($this->product, CostingMethod::Standard)['quantity'])->toBe(10)
            ->and($this->service->getTotalValuation(CostingMethod::Standard))->toBe([
                'total_quantity' => 10,
                'total_value' => 0,
                'sku_count' => 1,
                'location_count' => 1,
            ])
            ->and($this->service->createSnapshot(CostingMethod::Standard)->total_quantity)->toBe(10);
    });

    it('calculates total valuation across all locations', function (): void {
        $location2 = InventoryLocation::factory()->create(['is_active' => true]);

        InventoryCostLayer::factory()->create([
            'inventoryable_type' => $this->product->getMorphClass(),
            'inventoryable_id' => $this->product->id,
            'location_id' => $this->location->id,
            'costing_method' => CostingMethod::Fifo,
            'quantity' => 50,
            'remaining_quantity' => 50,
            'unit_cost_minor' => 1000,
        ]);

        InventoryCostLayer::factory()->create([
            'inventoryable_type' => $this->product->getMorphClass(),
            'inventoryable_id' => $this->product->id,
            'location_id' => $location2->id,
            'costing_method' => CostingMethod::Fifo,
            'quantity' => 30,
            'remaining_quantity' => 30,
            'unit_cost_minor' => 1500,
        ]);

        $result = $this->service->getTotalValuation(CostingMethod::Fifo);

        expect($result['total_quantity'])->toBe(80);
        expect($result['total_value'])->toBe(95000);
        expect($result['sku_count'])->toBe(1);
        expect($result['location_count'])->toBe(2);
    });
});

describe('createSnapshot', function (): void {
    it('uses standard costs consistently for totals and breakdowns in the configured currency', function (): void {
        config(['inventory.defaults.currency' => 'MYR']);
        InventoryLevel::factory()->create([
            'inventoryable_type' => $this->product->getMorphClass(),
            'inventoryable_id' => $this->product->getKey(),
            'location_id' => $this->location->id,
            'quantity_on_hand' => 10,
            'quantity_reserved' => 3,
        ]);
        InventoryStandardCost::factory()->create([
            'inventoryable_type' => $this->product->getMorphClass(),
            'inventoryable_id' => $this->product->getKey(),
            'standard_cost_minor' => 250,
            'currency' => 'MYR',
            'effective_from' => now()->subDay(),
            'effective_to' => null,
        ]);
        InventoryValuationSnapshot::factory()->create([
            'costing_method' => CostingMethod::Standard,
            'location_id' => null,
            'currency' => 'USD',
            'snapshot_date' => now()->subDay(),
        ]);

        $snapshot = $this->service->createSnapshot(CostingMethod::Standard);

        expect($snapshot->total_quantity)->toBe(10)
            ->and($snapshot->total_value_minor)->toBe(2500)
            ->and($snapshot->variance_from_previous_minor)->toBeNull()
            ->and($snapshot->breakdown[$this->product->getMorphClass()])->toBe(['units' => 10, 'value' => 2500])
            ->and($this->service->getLocationValuation($this->location->id, CostingMethod::Standard)['total_value'])->toBe(2500)
            ->and($this->service->calculateValuation($this->product, CostingMethod::Standard, $this->location->id))->toBe(['quantity' => 10, 'value' => 2500, 'average_cost' => 250]);
    });

    it('stores and aggregates valuation amounts beyond the PostgreSQL integer limit', function (): void {
        config(['inventory.defaults.currency' => 'MYR']);
        $fifo = app(FifoCostService::class);
        $fifo->addLayer($this->product, 50000, 50000, $this->location->id);

        expect($fifo->calculateValuation($this->product)['value'])->toBe(2500000000)
            ->and(app(InventoryValuesQuery::class)->total(CostingMethod::Fifo->value, 'MYR'))->toBe(2500000000)
            ->and($this->service->createSnapshot(CostingMethod::Fifo)->fresh()->total_value_minor)->toBe(2500000000);

        $cost = app(StandardCostService::class)->setStandardCost($this->product, 3000000000, CarbonImmutable::now());
        expect($cost->fresh()->standard_cost_minor)->toBe(3000000000);
    });

    it('creates a valuation snapshot', function (): void {
        InventoryCostLayer::factory()->create([
            'inventoryable_type' => $this->product->getMorphClass(),
            'inventoryable_id' => $this->product->id,
            'location_id' => $this->location->id,
            'costing_method' => CostingMethod::Fifo,
            'quantity' => 100,
            'remaining_quantity' => 100,
            'unit_cost_minor' => 1000,
        ]);

        $snapshot = $this->service->createSnapshot(CostingMethod::Fifo);

        expect($snapshot)->toBeInstanceOf(InventoryValuationSnapshot::class);
        expect($snapshot->total_quantity)->toBe(100);
        expect($snapshot->total_value_minor)->toBe(100000);
        expect($snapshot->costing_method)->toBe(CostingMethod::Fifo);
    });

    it('creates location-specific snapshot', function (): void {
        InventoryCostLayer::factory()->create([
            'inventoryable_type' => $this->product->getMorphClass(),
            'inventoryable_id' => $this->product->id,
            'location_id' => $this->location->id,
            'costing_method' => CostingMethod::Fifo,
            'quantity' => 50,
            'remaining_quantity' => 50,
            'unit_cost_minor' => 1000,
        ]);

        $snapshot = $this->service->createSnapshot(CostingMethod::Fifo, $this->location->id);

        expect($snapshot->location_id)->toBe($this->location->id);
        expect($snapshot->total_quantity)->toBe(50);
    });

    it('calculates variance from previous snapshot', function (): void {
        InventoryValuationSnapshot::factory()->create([
            'costing_method' => CostingMethod::Fifo,
            'location_id' => null,
            'total_value_minor' => 80000,
            'snapshot_date' => CarbonImmutable::now()->subDay(),
        ]);

        InventoryCostLayer::factory()->create([
            'inventoryable_type' => $this->product->getMorphClass(),
            'inventoryable_id' => $this->product->id,
            'location_id' => $this->location->id,
            'costing_method' => CostingMethod::Fifo,
            'quantity' => 100,
            'remaining_quantity' => 100,
            'unit_cost_minor' => 1000,
        ]);

        $snapshot = $this->service->createSnapshot(CostingMethod::Fifo);

        expect($snapshot->variance_from_previous_minor)->toBe(20000);
    });
});

describe('getLatestSnapshot', function (): void {
    it('returns latest snapshot for method', function (): void {
        InventoryValuationSnapshot::factory()->create([
            'costing_method' => CostingMethod::Fifo,
            'location_id' => null,
            'snapshot_date' => '2024-01-01',
        ]);

        $newer = InventoryValuationSnapshot::factory()->create([
            'costing_method' => CostingMethod::Fifo,
            'location_id' => null,
            'snapshot_date' => '2024-06-15',
        ]);

        $result = $this->service->getLatestSnapshot(CostingMethod::Fifo);

        expect($result->id)->toBe($newer->id);
    });

    it('filters by location', function (): void {
        InventoryValuationSnapshot::factory()->create([
            'costing_method' => CostingMethod::Fifo,
            'location_id' => null,
            'snapshot_date' => CarbonImmutable::now()->subDay(),
            'total_value_minor' => 100000,
        ]);

        $locationSnapshot = InventoryValuationSnapshot::factory()->create([
            'costing_method' => CostingMethod::Fifo,
            'location_id' => $this->location->id,
            'snapshot_date' => CarbonImmutable::now(),
            'total_value_minor' => 50000,
        ]);

        $result = $this->service->getLatestSnapshot(CostingMethod::Fifo, $this->location->id);

        expect($result->id)->toBe($locationSnapshot->id);
    });

    it('returns null when no snapshots exist', function (): void {
        $result = $this->service->getLatestSnapshot(CostingMethod::Fifo);

        expect($result)->toBeNull();
    });
});

describe('getSnapshotsForRange', function (): void {
    it('returns snapshots within date range', function (): void {
        InventoryValuationSnapshot::factory()->create([
            'costing_method' => CostingMethod::Fifo,
            'location_id' => null,
            'snapshot_date' => CarbonImmutable::now()->subDays(10),
        ]);

        InventoryValuationSnapshot::factory()->create([
            'costing_method' => CostingMethod::Fifo,
            'location_id' => null,
            'snapshot_date' => CarbonImmutable::now()->subDays(5),
        ]);

        InventoryValuationSnapshot::factory()->create([
            'costing_method' => CostingMethod::Fifo,
            'location_id' => null,
            'snapshot_date' => CarbonImmutable::now()->subDay(),
        ]);

        $result = $this->service->getSnapshotsForRange(
            CostingMethod::Fifo,
            CarbonImmutable::now()->subDays(7),
            CarbonImmutable::now()
        );

        expect($result)->toHaveCount(2);
    });
});

describe('compareValuations', function (): void {
    it('compares two costing methods', function (): void {
        InventoryCostLayer::factory()->create([
            'inventoryable_type' => $this->product->getMorphClass(),
            'inventoryable_id' => $this->product->id,
            'location_id' => $this->location->id,
            'costing_method' => CostingMethod::Fifo,
            'quantity' => 100,
            'remaining_quantity' => 100,
            'unit_cost_minor' => 1000,
        ]);

        InventoryCostLayer::factory()->create([
            'inventoryable_type' => $this->product->getMorphClass(),
            'inventoryable_id' => $this->product->id,
            'location_id' => $this->location->id,
            'costing_method' => CostingMethod::WeightedAverage,
            'quantity' => 100,
            'remaining_quantity' => 100,
            'unit_cost_minor' => 1200,
        ]);

        $result = $this->service->compareValuations(
            $this->product,
            CostingMethod::Fifo,
            CostingMethod::WeightedAverage
        );

        expect($result['method1']['value'])->toBe(100000);
        expect($result['method2']['value'])->toBe(120000);
        expect($result['difference'])->toBe(-20000);
    });
});

describe('generateLocationReport', function (): void {
    it('generates report for all active locations', function (): void {
        $location2 = InventoryLocation::factory()->create(['is_active' => true, 'name' => 'Warehouse B']);

        InventoryCostLayer::factory()->create([
            'inventoryable_type' => $this->product->getMorphClass(),
            'inventoryable_id' => $this->product->id,
            'location_id' => $this->location->id,
            'costing_method' => CostingMethod::Fifo,
            'quantity' => 50,
            'remaining_quantity' => 50,
            'unit_cost_minor' => 1000,
        ]);

        InventoryCostLayer::factory()->create([
            'inventoryable_type' => $this->product->getMorphClass(),
            'inventoryable_id' => $this->product->id,
            'location_id' => $location2->id,
            'costing_method' => CostingMethod::Fifo,
            'quantity' => 30,
            'remaining_quantity' => 30,
            'unit_cost_minor' => 2000,
        ]);

        $report = $this->service->generateLocationReport(CostingMethod::Fifo);

        expect($report)->toHaveKey($this->location->id);
        expect($report)->toHaveKey($location2->id);
        expect($report[$this->location->id]['quantity'])->toBe(50);
        expect($report[$location2->id]['quantity'])->toBe(30);
    });
});

describe('createDailySnapshots', function (): void {
    it('creates snapshots for all locations plus global', function (): void {
        $location2 = InventoryLocation::factory()->create(['is_active' => true]);

        InventoryCostLayer::factory()->create([
            'inventoryable_type' => $this->product->getMorphClass(),
            'inventoryable_id' => $this->product->id,
            'location_id' => $this->location->id,
            'costing_method' => CostingMethod::Fifo,
            'quantity' => 50,
            'remaining_quantity' => 50,
            'unit_cost_minor' => 1000,
        ]);

        $snapshots = $this->service->createDailySnapshots(CostingMethod::Fifo);

        expect($snapshots->count())->toBeGreaterThanOrEqual(2);
        expect($snapshots->first()->location_id)->toBeNull();
    });
});
