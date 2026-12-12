<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Portal;

use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->bind(Api\PortalContribution::class, Queries\PortalPanelContribution::class);
    }
}
