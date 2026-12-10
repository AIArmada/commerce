<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Conversions;

use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\FilamentAffiliates\Features\Conversions\EntryPoints\Filament\Policies\AffiliateConversionPolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;
        $this->app->tag(\AIArmada\FilamentAffiliates\Features\Conversions\Extensions\AdminPanelContribution::class, \AIArmada\FilamentAffiliates\Contracts\AdminPanelContribution::class);
        $this->app->tag(\AIArmada\FilamentAffiliates\Features\Conversions\Extensions\AffiliateRelations::class, \AIArmada\FilamentAffiliates\Contracts\AffiliateRelationContribution::class);

        $app->bind(Api\AffiliateConversionResourceAccess::class, Queries\AffiliateConversionResourceAuthorization::class);
    }

    public function boot(): void
    {
        Gate::policy(AffiliateConversion::class, AffiliateConversionPolicy::class);
    }
}
