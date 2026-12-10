<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Commissions;

use AIArmada\Affiliates\Features\Commissions\Models\AffiliateCommissionTemplate;
use AIArmada\FilamentAffiliates\Features\Commissions\EntryPoints\Filament\Policies\AffiliateCommissionTemplatePolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag(\AIArmada\FilamentAffiliates\Features\Commissions\Extensions\AdminPanelContribution::class, \AIArmada\FilamentAffiliates\Contracts\AdminPanelContribution::class);
    }

    public function boot(): void
    {
        Gate::policy(AffiliateCommissionTemplate::class, AffiliateCommissionTemplatePolicy::class);
    }
}
