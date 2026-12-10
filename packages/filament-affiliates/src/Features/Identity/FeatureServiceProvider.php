<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Identity;

use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\FilamentAffiliates\Features\Identity\EntryPoints\Filament\Policies\AffiliatePolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;
        $this->app->tag(\AIArmada\FilamentAffiliates\Features\Identity\Extensions\AdminPanelContribution::class, \AIArmada\FilamentAffiliates\Contracts\AdminPanelContribution::class);
        $this->app->tag(\AIArmada\FilamentAffiliates\Features\Identity\Extensions\AffiliateRelations::class, \AIArmada\FilamentAffiliates\Contracts\AffiliateRelationContribution::class);

        $app->bind(Api\AffiliateResourceAccess::class, Queries\AffiliateResourceAuthorization::class);
        $app->bind(Api\AffiliateAdminLinks::class, Queries\AffiliateResourceLinks::class);
    }

    public function boot(): void
    {
        Gate::policy(Affiliate::class, AffiliatePolicy::class);
    }
}
