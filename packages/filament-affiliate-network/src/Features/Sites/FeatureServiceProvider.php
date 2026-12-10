<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliateNetwork\Features\Sites;

use AIArmada\AffiliateNetwork\Features\Sites\Models\AffiliateSite;
use AIArmada\FilamentAffiliateNetwork\Features\Sites\EntryPoints\Filament\Policies\AffiliateSitePolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag(\AIArmada\FilamentAffiliateNetwork\Features\Sites\Extensions\PanelContribution::class, \AIArmada\FilamentAffiliateNetwork\Contracts\PanelContribution::class);
    }

    public function boot(): void
    {
        Gate::policy(AffiliateSite::class, AffiliateSitePolicy::class);
    }
}
