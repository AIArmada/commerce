<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Inventory\Fixtures\InventoryItem;
use AIArmada\Inventory\Enums\CostingMethod;
use AIArmada\Inventory\Features\Stock\Models\InventoryLocation;
use AIArmada\Inventory\Features\Valuation\Models\InventoryCostLayer;
use AIArmada\Inventory\Features\Valuation\Persistence\FifoCostService;
use Carbon\CarbonImmutable;

describe('FifoCostService', function (): void {
    beforeEach(function (): void {
        $this->service = new FifoCostService;
        $this->item = InventoryItem::create(['name' => 'Test Item']);
        $this->location = InventoryLocation::factory()->create(['is_active' => true]);
    });

    it('does not mix or consume cost layers in another currency', function (): void {
        config(['inventory.defaults.currency' => 'MYR']);
        $foreign = InventoryCostLayer::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'quantity' => 10,
            'remaining_quantity' => 10,
            'unit_cost_minor' => 900,
            'total_cost_minor' => 9000,
            'currency' => 'USD',
            'costing_method' => CostingMethod::Fifo,
        ]);

        $this->service->addLayer($this->item, 5, 100, $this->location->id);
        expect($this->service->calculateValuation($this->item, $this->location->id)['value'])->toBe(500)
            ->and($this->service->consume($this->item, 8, $this->location->id)['consumed'])->toBe(5)
            ->and($foreign->fresh()->remaining_quantity)->toBe(10)
            ->and($foreign->fresh()->unit_cost_minor)->toBe(900);
    });

    it('rejects negative costs and non-positive quantities', function (): void {
        expect(fn () => $this->service->addLayer($this->item, 0, 500, $this->location->id))
            ->toThrow(InvalidArgumentException::class)
            ->and(fn () => $this->service->addLayer($this->item, 1, -1, $this->location->id))
            ->toThrow(InvalidArgumentException::class)
            ->and(fn () => $this->service->consume($this->item, -1, $this->location->id))
            ->toThrow(InvalidArgumentException::class);
    });

    it('rejects overflowing layer values without creating a layer', function (): void {
        expect(fn () => $this->service->addLayer($this->item, 2, PHP_INT_MAX, $this->location->id))
            ->toThrow(OverflowException::class);

        expect(InventoryCostLayer::query()->forModel($this->item)->count())->toBe(0);
    });

    it('add layer', function (): void {
        $layer = $this->service->addLayer(
            $this->item,
            100,
            500,
            $this->location->id,
            null,
            'PO-001',
            CarbonImmutable::now()
        );

        expect($layer)->toBeInstanceOf(InventoryCostLayer::class);
        expect($layer->quantity)->toBe(100);
        expect($layer->remaining_quantity)->toBe(100);
        expect($layer->unit_cost_minor)->toBe(500);
        expect($layer->total_cost_minor)->toBe(50000);
        expect($layer->costing_method)->toBe(CostingMethod::Fifo);
    });

    it('consume from single layer', function (): void {
        $this->service->addLayer($this->item, 100, 500, $this->location->id);

        $result = $this->service->consume($this->item, 30, $this->location->id);

        expect($result['consumed'])->toBe(30);
        expect($result['cost'])->toBe(15000);
        expect($result['layers'])->toHaveCount(1);
    });

    it('consume across multiple layers fifo', function (): void {
        $this->service->addLayer($this->item, 50, 400, $this->location->id, null, null, CarbonImmutable::now()->subDays(2));
        $this->service->addLayer($this->item, 50, 600, $this->location->id, null, null, CarbonImmutable::now()->subDay());

        $result = $this->service->consume($this->item, 70, $this->location->id);

        expect($result['consumed'])->toBe(70);
        expect($result['cost'])->toBe(32000);
        expect($result['layers'])->toHaveCount(2);
    });

    it('uses the same deterministic FIFO order for estimates and consumption when timestamps tie', function (): void {
        $date = CarbonImmutable::parse('2026-01-01 00:00:00');
        $layers = [];

        foreach ([100, 200] as $cost) {
            $layers[] = InventoryCostLayer::factory()->create([
                'inventoryable_type' => $this->item->getMorphClass(),
                'inventoryable_id' => $this->item->getKey(),
                'location_id' => $this->location->id,
                'quantity' => 10,
                'remaining_quantity' => 10,
                'unit_cost_minor' => $cost,
                'total_cost_minor' => 10 * $cost,
                'currency' => config('inventory.defaults.currency', 'MYR'),
                'layer_date' => $date,
                'created_at' => $date,
            ]);
        }

        usort($layers, fn (InventoryCostLayer $a, InventoryCostLayer $b): int => strcmp($a->id, $b->id));

        expect($this->service->getOldestLayer($this->item, $this->location->id)->id)->toBe($layers[0]->id)
            ->and($this->service->estimateCogs($this->item, 1, $this->location->id))->toBe($layers[0]->unit_cost_minor)
            ->and($this->service->consume($this->item, 1, $this->location->id)['layers'][0]['layer_id'])->toBe($layers[0]->id);
    });

    it('consume returns partial when insufficient', function (): void {
        $this->service->addLayer($this->item, 30, 500, $this->location->id);

        $result = $this->service->consume($this->item, 50, $this->location->id);

        expect($result['consumed'])->toBe(30);
    });

    it('calculate valuation', function (): void {
        $this->service->addLayer($this->item, 100, 400, $this->location->id);
        $this->service->addLayer($this->item, 50, 600, $this->location->id);

        $valuation = $this->service->calculateValuation($this->item, $this->location->id);

        expect($valuation['quantity'])->toBe(150);
        expect($valuation['value'])->toBe(70000);
        expect($valuation['layers'])->toBe(2);
    });

    it('estimate cogs', function (): void {
        $this->service->addLayer($this->item, 50, 400, $this->location->id, null, null, CarbonImmutable::now()->subDays(2));
        $this->service->addLayer($this->item, 50, 600, $this->location->id, null, null, CarbonImmutable::now()->subDay());

        $cogs = $this->service->estimateCogs($this->item, 70, $this->location->id);

        expect($cogs)->toBe(32000);
    });

    it('get active layers', function (): void {
        $this->service->addLayer($this->item, 100, 500, $this->location->id);
        $this->service->addLayer($this->item, 50, 600, $this->location->id);

        $layers = $this->service->getActiveLayers($this->item, $this->location->id);

        expect($layers)->toHaveCount(2);
    });

    it('get oldest layer', function (): void {
        $this->service->addLayer($this->item, 100, 500, $this->location->id, null, null, CarbonImmutable::now()->subDays(2));
        $this->service->addLayer($this->item, 50, 600, $this->location->id, null, null, CarbonImmutable::now());

        $oldest = $this->service->getOldestLayer($this->item, $this->location->id);

        expect($oldest)->not->toBeNull();
        expect($oldest->unit_cost_minor)->toBe(500);
    });

    it('has available quantity true', function (): void {
        $this->service->addLayer($this->item, 100, 500, $this->location->id);

        $hasQuantity = $this->service->hasAvailableQuantity($this->item, 80, $this->location->id);

        expect($hasQuantity)->toBeTrue();
    });

    it('has available quantity false', function (): void {
        $this->service->addLayer($this->item, 50, 500, $this->location->id);

        $hasQuantity = $this->service->hasAvailableQuantity($this->item, 100, $this->location->id);

        expect($hasQuantity)->toBeFalse();
    });

    it('consume updates remaining quantity', function (): void {
        $layer = $this->service->addLayer($this->item, 100, 500, $this->location->id);

        $this->service->consume($this->item, 30, $this->location->id);

        expect($layer->fresh()->remaining_quantity)->toBe(70);
    });

    it('rolls back earlier FIFO consumption if a later layer write is cancelled', function (): void {
        $first = $this->service->addLayer($this->item, 10, 100, $this->location->id, layerDate: CarbonImmutable::now()->subDay());
        $second = $this->service->addLayer($this->item, 10, 200, $this->location->id);

        InventoryCostLayer::updating(static fn (InventoryCostLayer $layer): ?bool => $layer->is($second) ? false : null);

        try {
            expect(fn () => $this->service->consume($this->item, 15, $this->location->id))
                ->toThrow(RuntimeException::class, 'Cost layer consumption was cancelled.')
                ->and($first->fresh()->remaining_quantity)->toBe(10)
                ->and($second->fresh()->remaining_quantity)->toBe(10);
        } finally {
            InventoryCostLayer::flushEventListeners();
            InventoryCostLayer::clearBootedModels();
        }
    });
});
