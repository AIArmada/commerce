<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Fraud;

use AIArmada\Affiliates\Features\Fraud\Models\AffiliateFraudSignal;
use AIArmada\FilamentAffiliates\Features\Fraud\EntryPoints\Filament\Policies\AffiliateFraudSignalPolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag(\AIArmada\FilamentAffiliates\Features\Fraud\Extensions\AdminPanelContribution::class, \AIArmada\FilamentAffiliates\Contracts\AdminPanelContribution::class);
    }

    public function boot(): void
    {
        Gate::policy(AffiliateFraudSignal::class, AffiliateFraudSignalPolicy::class);
    }
}
