<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Fraud;

use AIArmada\Affiliates\Features\Fraud\Models\AffiliateFraudSignal;
use AIArmada\FilamentAffiliates\Contracts\AdminPanelContribution;
use AIArmada\FilamentAffiliates\Features\Fraud\EntryPoints\Filament\Policies\AffiliateFraudSignalPolicy;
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
        Gate::policy(AffiliateFraudSignal::class, AffiliateFraudSignalPolicy::class);
    }
}
