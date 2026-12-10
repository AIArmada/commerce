<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliateNetwork\Features\Postbacks;

use AIArmada\AffiliateNetwork\Features\Postbacks\Models\CreatorPostbackEndpoint;
use AIArmada\FilamentAffiliateNetwork\Contracts\PanelContribution;
use AIArmada\FilamentAffiliateNetwork\Features\Postbacks\EntryPoints\Filament\Policies\CreatorPostbackPolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag(Extensions\PanelContribution::class, PanelContribution::class);
    }

    public function boot(): void
    {
        Gate::policy(CreatorPostbackEndpoint::class, CreatorPostbackPolicy::class);
    }
}
