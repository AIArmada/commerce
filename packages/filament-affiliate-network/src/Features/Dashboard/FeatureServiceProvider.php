<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliateNetwork\Features\Dashboard;

use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag(\AIArmada\FilamentAffiliateNetwork\Features\Dashboard\Extensions\PanelContribution::class, \AIArmada\FilamentAffiliateNetwork\Contracts\PanelContribution::class);
    }
}
