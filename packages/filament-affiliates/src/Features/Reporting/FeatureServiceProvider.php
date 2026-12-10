<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Reporting;

use AIArmada\FilamentAffiliates\Contracts\AdminPanelContribution;
use AIArmada\FilamentAffiliates\Features\Reporting\Queries\AffiliateStatsAggregator;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;
        $this->app->tag(Extensions\AdminPanelContribution::class, AdminPanelContribution::class);

        $app->singleton(AffiliateStatsAggregator::class);
    }
}
