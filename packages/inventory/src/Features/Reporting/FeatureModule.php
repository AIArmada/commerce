<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Reporting;

use AIArmada\Inventory\Features\Reporting\Actions\ExportService;
use AIArmada\Inventory\Features\Reporting\Api\ReportingApi;
use AIArmada\Inventory\Features\Reporting\Queries\EloquentReportingApi;
use AIArmada\Inventory\Features\Reporting\Queries\InventoryKpiService;
use AIArmada\Inventory\Features\Reporting\Queries\InventoryReconciliationReport;
use AIArmada\Inventory\Platform\FeatureModule as FeatureModuleContract;
use Illuminate\Contracts\Foundation\Application;

final class FeatureModule implements FeatureModuleContract
{
    public function register(Application $app): void
    {
        $app->singleton(ExportService::class);
        $app->singleton(InventoryKpiService::class);
        $app->bind(ReportingApi::class, EloquentReportingApi::class);
        $app->singleton(InventoryReconciliationReport::class);
    }

    public function boot(Application $app): void {}
}
