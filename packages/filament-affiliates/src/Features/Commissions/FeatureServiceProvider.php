<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Commissions;

use AIArmada\Affiliates\Features\Commissions\Models\AffiliateCommissionTemplate;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateVolumeTier;
use AIArmada\FilamentAffiliates\Contracts\AdminPanelContribution;
use AIArmada\FilamentAffiliates\Features\Commissions\EntryPoints\Filament\Policies\AffiliateCommissionTemplatePolicy;
use AIArmada\FilamentAffiliates\Features\Commissions\EntryPoints\Filament\Policies\AffiliateVolumeTierPolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag(Extensions\AdminPanelContribution::class, AdminPanelContribution::class);
    }

    public function boot(): void
    {
        Gate::policy(AffiliateCommissionTemplate::class, AffiliateCommissionTemplatePolicy::class);
        Gate::policy(AffiliateVolumeTier::class, AffiliateVolumeTierPolicy::class);
    }
}
