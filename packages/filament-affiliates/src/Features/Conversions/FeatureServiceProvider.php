<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Conversions;

use AIArmada\Affiliates\Features\Conversions\Models\AffiliateBudgetCommitment;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateReconciliationDiscrepancy;
use AIArmada\FilamentAffiliates\Contracts\AdminPanelContribution;
use AIArmada\FilamentAffiliates\Contracts\AffiliateRelationContribution;
use AIArmada\FilamentAffiliates\Features\Conversions\EntryPoints\Filament\Policies\AffiliateBudgetCommitmentPolicy;
use AIArmada\FilamentAffiliates\Features\Conversions\EntryPoints\Filament\Policies\AffiliateConversionPolicy;
use AIArmada\FilamentAffiliates\Features\Conversions\EntryPoints\Filament\Policies\AffiliateReconciliationDiscrepancyPolicy;
use AIArmada\FilamentAffiliates\Features\Conversions\Extensions\AffiliateRelations;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;
        $this->app->tag(Extensions\AdminPanelContribution::class, AdminPanelContribution::class);
        $this->app->tag(AffiliateRelations::class, AffiliateRelationContribution::class);

        $app->bind(Api\AffiliateConversionResourceAccess::class, Queries\AffiliateConversionResourceAuthorization::class);
    }

    public function boot(): void
    {
        Gate::policy(AffiliateConversion::class, AffiliateConversionPolicy::class);
        Gate::policy(AffiliateReconciliationDiscrepancy::class, AffiliateReconciliationDiscrepancyPolicy::class);
        Gate::policy(AffiliateBudgetCommitment::class, AffiliateBudgetCommitmentPolicy::class);
    }
}
