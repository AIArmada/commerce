<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Payouts;

use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayout;
use AIArmada\FilamentAffiliates\Contracts\AdminPanelContribution;
use AIArmada\FilamentAffiliates\Contracts\AffiliateRelationContribution;
use AIArmada\FilamentAffiliates\Features\Payouts\EntryPoints\Filament\Policies\AffiliatePayoutPolicy;
use AIArmada\FilamentAffiliates\Features\Payouts\Extensions\AffiliateRelations;
use AIArmada\FilamentAffiliates\Features\Payouts\Queries\PayoutExportService;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;
        $this->app->tag(Extensions\AdminPanelContribution::class, AdminPanelContribution::class);
        $this->app->tag(AffiliateRelations::class, AffiliateRelationContribution::class);

        $app->singleton(PayoutExportService::class);
    }

    public function boot(): void
    {
        Gate::policy(AffiliatePayout::class, AffiliatePayoutPolicy::class);
    }
}
