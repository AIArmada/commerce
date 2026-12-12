<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliateNetwork\Features\Dashboard;

use AIArmada\FilamentAffiliateNetwork\Contracts\PanelContribution;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag(Extensions\PanelContribution::class, PanelContribution::class);
    }
}
