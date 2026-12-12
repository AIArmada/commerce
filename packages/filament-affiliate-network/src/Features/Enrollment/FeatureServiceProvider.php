<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliateNetwork\Features\Enrollment;

use AIArmada\AffiliateNetwork\Features\Enrollment\Models\AffiliateOfferApplication;
use AIArmada\FilamentAffiliateNetwork\Contracts\PanelContribution;
use AIArmada\FilamentAffiliateNetwork\Features\Enrollment\EntryPoints\Filament\Policies\AffiliateOfferApplicationPolicy;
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
        Gate::policy(AffiliateOfferApplication::class, AffiliateOfferApplicationPolicy::class);
    }
}
