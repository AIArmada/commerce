<?php

declare(strict_types=1);

namespace AIArmada\FilamentEngagement\Features\Overview;

use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag(\AIArmada\FilamentEngagement\Features\Overview\Extensions\AdminPanelContribution::class, \AIArmada\FilamentEngagement\Contracts\AdminPanelContribution::class);
    }
}
