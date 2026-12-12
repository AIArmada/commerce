<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Valuation;

use AIArmada\Inventory\Contracts\LocationReferenceCheck;
use AIArmada\Inventory\Features\Valuation\Api\InventoryValues;
use AIArmada\Inventory\Features\Valuation\Api\ValuationExportRows;
use AIArmada\Inventory\Features\Valuation\EntryPoints\Console\CreateValuationSnapshotCommand;
use AIArmada\Inventory\Features\Valuation\Extensions\LocationReferences;
use AIArmada\Inventory\Features\Valuation\Persistence\FifoCostService;
use AIArmada\Inventory\Features\Valuation\Persistence\StandardCostService;
use AIArmada\Inventory\Features\Valuation\Persistence\ValuationService;
use AIArmada\Inventory\Features\Valuation\Persistence\WeightedAverageCostService;
use AIArmada\Inventory\Features\Valuation\Queries\InventoryValuesQuery;
use AIArmada\Inventory\Features\Valuation\Queries\ValuationExportRowsQuery;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;
        $this->app->tag(LocationReferences::class, LocationReferenceCheck::class);

        $app->singleton(InventoryValues::class, InventoryValuesQuery::class);
        $app->singleton(ValuationExportRows::class, ValuationExportRowsQuery::class);
        $app->singleton(FifoCostService::class);
        $app->singleton(StandardCostService::class);
        $app->singleton(ValuationService::class);
        $app->singleton(WeightedAverageCostService::class);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([CreateValuationSnapshotCommand::class]);
        }
    }
}
