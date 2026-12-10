<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Replenishment;

use AIArmada\Inventory\Contracts\LocationReferenceCheck;
use AIArmada\Inventory\Features\Replenishment\Api\ReorderSuggestionCounts;
use AIArmada\Inventory\Features\Replenishment\Extensions\LocationReferences;
use AIArmada\Inventory\Features\Replenishment\Persistence\DemandForecastService;
use AIArmada\Inventory\Features\Replenishment\Persistence\ReplenishmentService;
use AIArmada\Inventory\Features\Replenishment\Queries\ReorderSuggestionCountsQuery;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;
        $this->app->tag(LocationReferences::class, LocationReferenceCheck::class);

        $app->singleton(ReorderSuggestionCounts::class, ReorderSuggestionCountsQuery::class);
        $app->singleton(DemandForecastService::class);
        $app->singleton(ReplenishmentService::class);
    }
}
