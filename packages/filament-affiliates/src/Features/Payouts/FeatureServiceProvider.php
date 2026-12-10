<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Payouts;

use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayout;
use AIArmada\FilamentAffiliates\Features\Payouts\EntryPoints\Filament\Policies\AffiliatePayoutPolicy;
use AIArmada\FilamentAffiliates\Features\Payouts\Queries\PayoutExportService;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;
        $this->app->tag(\AIArmada\FilamentAffiliates\Features\Payouts\Extensions\AdminPanelContribution::class, \AIArmada\FilamentAffiliates\Contracts\AdminPanelContribution::class);
        $this->app->tag(\AIArmada\FilamentAffiliates\Features\Payouts\Extensions\AffiliateRelations::class, \AIArmada\FilamentAffiliates\Contracts\AffiliateRelationContribution::class);

        $app->singleton(PayoutExportService::class);
    }

    public function boot(): void
    {
        Gate::policy(AffiliatePayout::class, AffiliatePayoutPolicy::class);
    }
}
