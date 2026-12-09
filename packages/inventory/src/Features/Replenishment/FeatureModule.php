<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Replenishment;

use AIArmada\Inventory\Features\Replenishment\Api\ReorderSuggestionCounts;
use AIArmada\Inventory\Features\Replenishment\Api\ReplenishmentApi;
use AIArmada\Inventory\Features\Replenishment\Persistence\DemandForecastService;
use AIArmada\Inventory\Features\Replenishment\Persistence\ReplenishmentService;
use AIArmada\Inventory\Features\Replenishment\Queries\EloquentReplenishmentApi;
use AIArmada\Inventory\Features\Replenishment\Queries\ReorderSuggestionCountsQuery;
use AIArmada\Inventory\Platform\FeatureModule as FeatureModuleContract;
use Illuminate\Contracts\Foundation\Application;

final class FeatureModule implements FeatureModuleContract
{
    public function register(Application $app): void
    {
        $app->singleton(ReorderSuggestionCounts::class, ReorderSuggestionCountsQuery::class);
        $app->bind(ReplenishmentApi::class, EloquentReplenishmentApi::class);
        $app->singleton(DemandForecastService::class);
        $app->singleton(ReplenishmentService::class);
    }

    public function boot(Application $app): void {}
}
