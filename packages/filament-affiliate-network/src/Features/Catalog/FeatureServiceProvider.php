<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliateNetwork\Features\Catalog;

use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOfferCategory;
use AIArmada\FilamentAffiliateNetwork\Features\Catalog\EntryPoints\Filament\Policies\AffiliateOfferCategoryPolicy;
use AIArmada\FilamentAffiliateNetwork\Features\Catalog\EntryPoints\Filament\Policies\AffiliateOfferPolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag(\AIArmada\FilamentAffiliateNetwork\Features\Catalog\Extensions\PanelContribution::class, \AIArmada\FilamentAffiliateNetwork\Contracts\PanelContribution::class);
    }

    public function boot(): void
    {
        Gate::policy(AffiliateOffer::class, AffiliateOfferPolicy::class);
        Gate::policy(AffiliateOfferCategory::class, AffiliateOfferCategoryPolicy::class);
    }
}
