<?php

declare(strict_types=1);

namespace AIArmada\Inventory;

use AIArmada\Inventory\Contracts\CheckoutReservationServiceInterface;
use AIArmada\Inventory\Contracts\ScopedCapacityReservationServiceInterface;
use AIArmada\Inventory\Features\Backorders\Persistence\BackorderService;
use AIArmada\Inventory\Features\Replenishment\Persistence\DemandForecastService;
use AIArmada\Inventory\Features\Replenishment\Persistence\ReplenishmentService;
use AIArmada\Inventory\Features\Reporting\Actions\ExportService;
use AIArmada\Inventory\Features\Reporting\Queries\InventoryKpiService;
use AIArmada\Inventory\Features\Reporting\Queries\InventoryReconciliationReport;
use AIArmada\Inventory\Features\Reservations\EntryPoints\Console\CleanupExpiredAllocationsCommand;
use AIArmada\Inventory\Features\Reservations\Persistence\CheckoutReservationService;
use AIArmada\Inventory\Features\Reservations\Persistence\InventoryAllocationService;
use AIArmada\Inventory\Features\Stock\Queries\FulfillmentLocationService;
use AIArmada\Inventory\Features\Stock\Queries\MovementAnalysisReport;
use AIArmada\Inventory\Features\Stock\Queries\StockLevelReport;
use AIArmada\Inventory\Features\Stock\Services\InventoryService;
use AIArmada\Inventory\Features\Traceability\Persistence\BatchService;
use AIArmada\Inventory\Features\Traceability\Persistence\SerialService;
use AIArmada\Inventory\Features\Traceability\Queries\SerialLookupService;
use AIArmada\Inventory\Features\Valuation\EntryPoints\Console\CreateValuationSnapshotCommand;
use AIArmada\Inventory\Features\Valuation\Persistence\FifoCostService;
use AIArmada\Inventory\Features\Valuation\Persistence\StandardCostService;
use AIArmada\Inventory\Features\Valuation\Persistence\ValuationService;
use AIArmada\Inventory\Features\Valuation\Persistence\WeightedAverageCostService;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

final class InventoryServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('inventory')
            ->hasConfigFile()
            ->runsMigrations()
            ->discoversMigrations()
            ->hasCommands([
                CleanupExpiredAllocationsCommand::class,
                CreateValuationSnapshotCommand::class,
            ]);
    }

    public function packageRegistered(): void
    {
        $this->registerFeatures();
        $this->app->register(InventoryRelationsServiceProvider::class);
    }

    /**
     * @return array<int, string>
     */
    public function provides(): array
    {
        return [
            InventoryService::class,
            InventoryAllocationService::class,
            BatchService::class,
            SerialService::class,
            SerialLookupService::class,
            FifoCostService::class,
            WeightedAverageCostService::class,
            StandardCostService::class,
            ValuationService::class,
            BackorderService::class,
            DemandForecastService::class,
            ReplenishmentService::class,
            InventoryKpiService::class,
            InventoryReconciliationReport::class,
            MovementAnalysisReport::class,
            StockLevelReport::class,
            ExportService::class,
            FulfillmentLocationService::class,
            CheckoutReservationServiceInterface::class,
            CheckoutReservationService::class,
            ScopedCapacityReservationServiceInterface::class,
            'inventory',
            'inventory.allocations',
        ];
    }

    private function registerFeatures(): void
    {
        $this->app->register(Features\Backorders\FeatureServiceProvider::class);
        $this->app->register(Features\Replenishment\FeatureServiceProvider::class);
        $this->app->register(Features\Reporting\FeatureServiceProvider::class);
        $this->app->register(Features\Reservations\FeatureServiceProvider::class);
        $this->app->register(Features\ScopedCapacity\FeatureServiceProvider::class);
        $this->app->register(Features\Stock\FeatureServiceProvider::class);
        $this->app->register(Features\Traceability\FeatureServiceProvider::class);
        $this->app->register(Features\Valuation\FeatureServiceProvider::class);
    }
}
