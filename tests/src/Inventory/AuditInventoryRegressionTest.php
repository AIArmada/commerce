<?php

declare(strict_types=1);

use AIArmada\Cart\Events\CartDestroyed;
use AIArmada\Commerce\Tests\Inventory\Fixtures\InventoryItem;
use AIArmada\Inventory\Contracts\CheckoutReservationServiceInterface;
use AIArmada\Inventory\Contracts\ProvidesInventoryCommitContext;
use AIArmada\Inventory\Data\ReservationLine;
use AIArmada\Inventory\Enums\CostingMethod;
use AIArmada\Inventory\Enums\TemperatureZone;
use AIArmada\Inventory\Features\Backorders\Persistence\BackorderService;
use AIArmada\Inventory\Features\Replenishment\Persistence\DemandForecastService;
use AIArmada\Inventory\Features\Replenishment\Persistence\ReplenishmentService;
use AIArmada\Inventory\Features\Reservations\EntryPoints\Listeners\CommitInventoryOnPayment;
use AIArmada\Inventory\Features\Reservations\EntryPoints\Listeners\ReleaseInventoryOnCartClear;
use AIArmada\Inventory\Features\Reservations\Models\InventoryAllocation;
use AIArmada\Inventory\Features\Reservations\Persistence\CheckoutReservationService;
use AIArmada\Inventory\Features\Reservations\Persistence\InventoryAllocationService;
use AIArmada\Inventory\Features\Reservations\Queries\CartReservationIdentity;
use AIArmada\Inventory\Features\Stock\Models\InventoryLevel;
use AIArmada\Inventory\Features\Stock\Models\InventoryLocation;
use AIArmada\Inventory\Features\Stock\Persistence\LocationTreeService;
use AIArmada\Inventory\Features\Stock\Services\InventoryService;
use AIArmada\Inventory\Features\Traceability\Models\InventoryBatch;
use AIArmada\Inventory\Features\Valuation\EntryPoints\Console\CreateValuationSnapshotCommand;
use AIArmada\Inventory\Features\Valuation\Persistence\ValuationService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

describe('Inventory audit regressions', function (): void {
    it('rejects incompatible temperature zones on location create and move', function (): void {
        $service = app(LocationTreeService::class);
        $ambient = $service->createLocation('Ambient Root', 'AMB-ROOT', null, TemperatureZone::Ambient);

        expect(fn () => $service->createLocation('Chilled Child', 'CHL-CHILD', $ambient, TemperatureZone::Chilled))
            ->toThrow(InvalidArgumentException::class);

        $chilled = $service->createLocation('Chilled Root', 'CHL-ROOT', null, TemperatureZone::Chilled);

        expect(fn () => $service->moveLocation($chilled, $ambient))
            ->toThrow(InvalidArgumentException::class);
    });

    it('rejects backorders for inactive locations when owner scoping is disabled', function (): void {
        config()->set('inventory.owner.enabled', false);

        $item = InventoryItem::create(['name' => 'Inactive Location Item']);
        $location = InventoryLocation::factory()->create(['is_active' => false]);

        expect(fn () => (new BackorderService)->create($item, 5, $location->id))
            ->toThrow(InvalidArgumentException::class);
    });

    it('cancels direct batch deletion when received or on-hand stock remains', function (): void {
        $item = InventoryItem::create(['name' => 'Protected Batch Item']);
        $location = InventoryLocation::factory()->create();
        $batch = InventoryBatch::factory()->create([
            'inventoryable_type' => $item->getMorphClass(),
            'inventoryable_id' => $item->getKey(),
            'location_id' => $location->id,
            'quantity_received' => 5,
            'quantity_on_hand' => 5,
            'quantity_reserved' => 0,
        ]);

        expect($batch->delete())->toBeFalse()
            ->and(InventoryBatch::query()->whereKey($batch->id)->exists())->toBeTrue();
    });

    it('batches replenishment suggestion generation per candidate chunk', function (): void {
        $location = InventoryLocation::factory()->create(['is_active' => true]);

        foreach (range(1, 5) as $index) {
            $item = InventoryItem::create(['name' => "Replenish Item {$index}"]);
            InventoryLevel::factory()->create([
                'inventoryable_type' => $item->getMorphClass(),
                'inventoryable_id' => $item->getKey(),
                'location_id' => $location->id,
                'quantity_on_hand' => 5,
                'quantity_reserved' => 0,
                'reorder_point' => 20,
            ]);
        }

        $service = new ReplenishmentService(new DemandForecastService);

        DB::enableQueryLog();
        DB::flushQueryLog();

        try {
            $suggestions = $service->generateSuggestions();
            $queryCount = count(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        expect($suggestions)->toHaveCount(5)
            ->and($queryCount)->toBeLessThanOrEqual(15);
    });

    it('releases allocations for real CartDestroyed identifier references', function (): void {
        $item = InventoryItem::create(['name' => 'Destroyed Cart Item']);
        $location = InventoryLocation::factory()->create();
        $level = InventoryLevel::factory()->create([
            'inventoryable_type' => $item->getMorphClass(),
            'inventoryable_id' => $item->getKey(),
            'location_id' => $location->id,
            'quantity_on_hand' => 100,
            'quantity_reserved' => 0,
        ]);

        $allocationService = app(InventoryAllocationService::class);
        $reference = CartReservationIdentity::referenceFor('audit_cart', 'default');
        $allocationService->allocate($item, 5, $reference, 30);

        (new ReleaseInventoryOnCartClear($allocationService))->handleDestroyed(
            new CartDestroyed(identifier: 'audit_cart', instance: 'default', cartId: null)
        );

        expect(InventoryAllocation::query()->where('cart_id', $reference)->count())->toBe(0)
            ->and($level->fresh()->quantity_reserved)->toBe(0);
    });

    it('rejects unsupported valuation costing methods consistently', function (): void {
        foreach ([CostingMethod::Lifo, CostingMethod::SpecificIdentification] as $method) {
            expect(fn () => app(ValuationService::class)->createSnapshot($method))
                ->toThrow(InvalidArgumentException::class, 'Unsupported costing method');
        }

        expect(Artisan::call('inventory:create-valuation-snapshot', ['--method' => 'lifo']))
            ->toBe(CreateValuationSnapshotCommand::FAILURE)
            ->and(Artisan::output())->toContain('Valid methods: fifo, weighted_average, standard');
    });

    it('falls back to cart allocation commit when a reservation was already released', function (): void {
        config()->set('inventory.owner.enabled', false);
        config()->set('inventory.models.product', InventoryItem::class);

        $item = InventoryItem::create(['name' => 'Expired Reservation Item']);
        $location = InventoryLocation::factory()->create();
        app(InventoryService::class)->receive($item, $location->id, 100);

        $reservationService = app(CheckoutReservationServiceInterface::class);
        $reservationService->reserve('expired-cart', [
            new ReservationLine(productId: (string) $item->getKey(), quantity: 2),
        ], 900);
        $reservationService->release('expired-cart');

        $allocationService = app(InventoryAllocationService::class);
        $allocationService->allocate($item, 3, 'expired-cart', 30);

        $listener = new CommitInventoryOnPayment(
            $allocationService,
            app(CheckoutReservationService::class),
        );

        $event = new class implements ProvidesInventoryCommitContext
        {
            public function inventoryCartId(): ?string
            {
                return 'expired-cart';
            }

            public function inventoryOrderReference(): ?string
            {
                return 'expired-order';
            }
        };

        expect(fn () => $listener->handle($event))->not->toThrow(Throwable::class)
            ->and(InventoryAllocation::query()->where('cart_id', 'expired-cart')->count())->toBe(0);
    });
});
