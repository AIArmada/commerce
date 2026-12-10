<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Reporting;

use AIArmada\FilamentAffiliates\Features\Reporting\Queries\AffiliateStatsAggregator;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;
        $this->app->tag(\AIArmada\FilamentAffiliates\Features\Reporting\Extensions\AdminPanelContribution::class, \AIArmada\FilamentAffiliates\Contracts\AdminPanelContribution::class);

        $app->singleton(AffiliateStatsAggregator::class);
    }
}
