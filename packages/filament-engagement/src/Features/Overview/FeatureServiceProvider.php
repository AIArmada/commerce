<?php

declare(strict_types=1);

namespace AIArmada\FilamentEngagement\Features\Overview;

use AIArmada\FilamentEngagement\Contracts\AdminPanelContribution;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag(Extensions\AdminPanelContribution::class, AdminPanelContribution::class);
    }
}
