<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Reporting;

use AIArmada\Inventory\Features\Reporting\Actions\ExportService;
use AIArmada\Inventory\Features\Reporting\Queries\InventoryKpiService;
use AIArmada\Inventory\Features\Reporting\Queries\InventoryReconciliationReport;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->singleton(ExportService::class);
        $app->singleton(InventoryKpiService::class);
        $app->singleton(InventoryReconciliationReport::class);
    }
}
