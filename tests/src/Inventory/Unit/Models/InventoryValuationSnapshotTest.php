<?php

declare(strict_types=1);

use AIArmada\Inventory\Enums\CostingMethod;
use AIArmada\Inventory\Features\Stock\Models\InventoryLocation;
use AIArmada\Inventory\Features\Valuation\Models\InventoryValuationSnapshot;
use Carbon\CarbonImmutable;

beforeEach(function (): void {
    $this->location = InventoryLocation::factory()->create();
});

describe('InventoryValuationSnapshot', function (): void {
    describe('relationships', function (): void {
        it('belongs to location', function (): void {
            $snapshot = InventoryValuationSnapshot::create([
                'location_id' => $this->location->id,
                'costing_method' => CostingMethod::WeightedAverage,
                'snapshot_date' => CarbonImmutable::now(),
                'total_quantity' => 100,
                'total_value_minor' => 10000,
                'average_unit_cost_minor' => 100,
                'currency' => 'USD',
                'sku_count' => 5,
            ]);

            expect($snapshot->location)->not->toBeNull();
            expect($snapshot->location->id)->toBe($this->location->id);
        });
    });

    it('filters and orders snapshots by location, method and date', function (): void {
        $local = InventoryValuationSnapshot::create([
            'location_id' => $this->location->id,
            'costing_method' => CostingMethod::WeightedAverage,
            'snapshot_date' => CarbonImmutable::now(),
            'total_quantity' => 100,
            'total_value_minor' => 10000,
            'average_unit_cost_minor' => 100,
            'currency' => 'USD',
            'sku_count' => 5,
        ]);

        $global = InventoryValuationSnapshot::create([
            'location_id' => null,
            'costing_method' => CostingMethod::Fifo,
            'snapshot_date' => CarbonImmutable::now()->subDays(5),
            'total_quantity' => 200,
            'total_value_minor' => 25000,
            'average_unit_cost_minor' => 125,
            'currency' => 'USD',
            'sku_count' => 10,
        ]);

        expect(InventoryValuationSnapshot::forLocation($this->location->id)->pluck('id')->all())->toBe([$local->id]);
        expect(InventoryValuationSnapshot::allLocations()->pluck('id')->all())->toBe([$global->id]);
        expect(InventoryValuationSnapshot::usingMethod(CostingMethod::Fifo)->pluck('id')->all())->toBe([$global->id]);
        expect(InventoryValuationSnapshot::usingMethod(CostingMethod::WeightedAverage)->pluck('id')->all())->toBe([$local->id]);
        expect(InventoryValuationSnapshot::onDate(CarbonImmutable::now())->pluck('id')->all())->toBe([$local->id]);
        expect(InventoryValuationSnapshot::betweenDates(
            CarbonImmutable::now()->subDays(7),
            CarbonImmutable::now()->addDay()
        )->latestBySnapshotDate()->pluck('id')->all())->toBe([$local->id, $global->id]);
        expect(InventoryValuationSnapshot::latestBySnapshotDate()->pluck('id')->all())->toBe([$local->id, $global->id]);
    });

    describe('variance', function (): void {
        it('recognizes a positive variance', function (): void {
            $snapshot = InventoryValuationSnapshot::create([
                'costing_method' => CostingMethod::WeightedAverage,
                'snapshot_date' => CarbonImmutable::now(),
                'total_quantity' => 100,
                'total_value_minor' => 10000,
                'average_unit_cost_minor' => 100,
                'currency' => 'USD',
                'sku_count' => 5,
                'variance_from_previous_minor' => 500,
            ]);

            expect($snapshot->hasVariance())->toBeTrue();
            expect($snapshot->isPositiveVariance())->toBeTrue();
            expect($snapshot->isNegativeVariance())->toBeFalse();
        });

        it('recognizes a negative variance', function (): void {
            $snapshot = InventoryValuationSnapshot::create([
                'costing_method' => CostingMethod::WeightedAverage,
                'snapshot_date' => CarbonImmutable::now(),
                'total_quantity' => 100,
                'total_value_minor' => 10000,
                'average_unit_cost_minor' => 100,
                'currency' => 'USD',
                'sku_count' => 5,
                'variance_from_previous_minor' => -500,
            ]);

            expect($snapshot->hasVariance())->toBeTrue();
            expect($snapshot->isPositiveVariance())->toBeFalse();
            expect($snapshot->isNegativeVariance())->toBeTrue();
        });

        it('recognizes missing variance', function (): void {
            $snapshot = InventoryValuationSnapshot::create([
                'costing_method' => CostingMethod::WeightedAverage,
                'snapshot_date' => CarbonImmutable::now(),
                'total_quantity' => 100,
                'total_value_minor' => 10000,
                'average_unit_cost_minor' => 100,
                'currency' => 'USD',
                'sku_count' => 5,
                'variance_from_previous_minor' => null,
            ]);

            expect($snapshot->hasVariance())->toBeFalse();
            expect($snapshot->isPositiveVariance())->toBeFalse();
            expect($snapshot->isNegativeVariance())->toBeFalse();
            expect($snapshot->variancePercentage())->toBeNull();
        });

        it('returns false when variance is zero', function (): void {
            $snapshot = InventoryValuationSnapshot::create([
                'costing_method' => CostingMethod::WeightedAverage,
                'snapshot_date' => CarbonImmutable::now(),
                'total_quantity' => 100,
                'total_value_minor' => 10000,
                'average_unit_cost_minor' => 100,
                'currency' => 'USD',
                'sku_count' => 5,
                'variance_from_previous_minor' => 0,
            ]);

            expect($snapshot->hasVariance())->toBeFalse();
        });

        it('calculates variance percentage correctly', function (): void {
            $snapshot = InventoryValuationSnapshot::create([
                'costing_method' => CostingMethod::WeightedAverage,
                'snapshot_date' => CarbonImmutable::now(),
                'total_quantity' => 100,
                'total_value_minor' => 11000,
                'average_unit_cost_minor' => 110,
                'currency' => 'USD',
                'sku_count' => 5,
                'variance_from_previous_minor' => 1000,
            ]);

            expect($snapshot->variancePercentage())->toBe(10.0);
        });

        it('returns null when previous value would be zero', function (): void {
            $snapshot = InventoryValuationSnapshot::create([
                'costing_method' => CostingMethod::WeightedAverage,
                'snapshot_date' => CarbonImmutable::now(),
                'total_quantity' => 100,
                'total_value_minor' => 5000,
                'average_unit_cost_minor' => 50,
                'currency' => 'USD',
                'sku_count' => 5,
                'variance_from_previous_minor' => 5000,
            ]);

            expect($snapshot->variancePercentage())->toBeNull();
        });
    });

    describe('getBreakdownByType', function (): void {
        it('returns breakdown data for a specific type', function (): void {
            $snapshot = InventoryValuationSnapshot::create([
                'costing_method' => CostingMethod::WeightedAverage,
                'snapshot_date' => CarbonImmutable::now(),
                'total_quantity' => 100,
                'total_value_minor' => 10000,
                'average_unit_cost_minor' => 100,
                'currency' => 'USD',
                'sku_count' => 5,
                'breakdown' => [
                    'raw_materials' => ['type' => 'raw_materials', 'units' => 50, 'value' => 5000],
                    'finished_goods' => ['type' => 'finished_goods', 'units' => 50, 'value' => 5000],
                ],
            ]);

            $rawMaterials = $snapshot->getBreakdownByType('raw_materials');

            expect($rawMaterials)->toBeArray();
            expect($rawMaterials['units'])->toBe(50);
            expect($rawMaterials['value'])->toBe(5000);
        });

        it('returns null for non-existent type', function (): void {
            $snapshot = InventoryValuationSnapshot::create([
                'costing_method' => CostingMethod::WeightedAverage,
                'snapshot_date' => CarbonImmutable::now(),
                'total_quantity' => 100,
                'total_value_minor' => 10000,
                'average_unit_cost_minor' => 100,
                'currency' => 'USD',
                'sku_count' => 5,
                'breakdown' => [
                    'raw_materials' => ['type' => 'raw_materials', 'units' => 50, 'value' => 5000],
                ],
            ]);

            expect($snapshot->getBreakdownByType('work_in_progress'))->toBeNull();
        });

        it('returns null when breakdown is null', function (): void {
            $snapshot = InventoryValuationSnapshot::create([
                'costing_method' => CostingMethod::WeightedAverage,
                'snapshot_date' => CarbonImmutable::now(),
                'total_quantity' => 100,
                'total_value_minor' => 10000,
                'average_unit_cost_minor' => 100,
                'currency' => 'USD',
                'sku_count' => 5,
                'breakdown' => null,
            ]);

            expect($snapshot->getBreakdownByType('raw_materials'))->toBeNull();
        });
    });

    describe('casts', function (): void {
        it('casts costing_method to enum', function (): void {
            $snapshot = InventoryValuationSnapshot::create([
                'costing_method' => CostingMethod::Fifo->value,
                'snapshot_date' => CarbonImmutable::now(),
                'total_quantity' => 100,
                'total_value_minor' => 10000,
                'average_unit_cost_minor' => 100,
                'currency' => 'USD',
                'sku_count' => 5,
            ]);

            expect($snapshot->costing_method)->toBe(CostingMethod::Fifo);
        });

        it('casts snapshot_date to date', function (): void {
            $snapshot = InventoryValuationSnapshot::create([
                'costing_method' => CostingMethod::WeightedAverage,
                'snapshot_date' => '2024-06-15',
                'total_quantity' => 100,
                'total_value_minor' => 10000,
                'average_unit_cost_minor' => 100,
                'currency' => 'USD',
                'sku_count' => 5,
            ]);

            expect($snapshot->snapshot_date)->toBeInstanceOf(CarbonImmutable::class);
        });

        it('casts integer fields correctly', function (): void {
            $snapshot = InventoryValuationSnapshot::create([
                'costing_method' => CostingMethod::WeightedAverage,
                'snapshot_date' => CarbonImmutable::now(),
                'total_quantity' => '100',
                'total_value_minor' => '10000',
                'average_unit_cost_minor' => '100',
                'currency' => 'USD',
                'sku_count' => '5',
                'variance_from_previous_minor' => '500',
            ]);

            expect($snapshot->total_quantity)->toBeInt();
            expect($snapshot->total_value_minor)->toBeInt();
            expect($snapshot->average_unit_cost_minor)->toBeInt();
            expect($snapshot->sku_count)->toBeInt();
            expect($snapshot->variance_from_previous_minor)->toBeInt();
        });

        it('casts breakdown to array', function (): void {
            $snapshot = InventoryValuationSnapshot::create([
                'costing_method' => CostingMethod::WeightedAverage,
                'snapshot_date' => CarbonImmutable::now(),
                'total_quantity' => 100,
                'total_value_minor' => 10000,
                'average_unit_cost_minor' => 100,
                'currency' => 'USD',
                'sku_count' => 5,
                'breakdown' => ['test' => 'data'],
            ]);

            expect($snapshot->breakdown)->toBeArray();
        });

        it('casts metadata to array', function (): void {
            $snapshot = InventoryValuationSnapshot::create([
                'costing_method' => CostingMethod::WeightedAverage,
                'snapshot_date' => CarbonImmutable::now(),
                'total_quantity' => 100,
                'total_value_minor' => 10000,
                'average_unit_cost_minor' => 100,
                'currency' => 'USD',
                'sku_count' => 5,
                'metadata' => ['generated_by' => 'system'],
            ]);

            expect($snapshot->metadata)->toBeArray();
        });
    });
});
