<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Attribution;

use AIArmada\Affiliates\Features\Attribution\Models\AffiliateCustomerAssignment;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateLink;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateTouchpoint;
use AIArmada\FilamentAffiliates\Contracts\AdminPanelContribution;
use AIArmada\FilamentAffiliates\Features\Attribution\EntryPoints\Filament\Policies\AffiliateCustomerAssignmentPolicy;
use AIArmada\FilamentAffiliates\Features\Attribution\EntryPoints\Filament\Policies\AffiliateLinkPolicy;
use AIArmada\FilamentAffiliates\Features\Attribution\EntryPoints\Filament\Policies\AffiliateTouchpointPolicy;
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
        Gate::policy(AffiliateLink::class, AffiliateLinkPolicy::class);
        Gate::policy(AffiliateTouchpoint::class, AffiliateTouchpointPolicy::class);
        Gate::policy(AffiliateCustomerAssignment::class, AffiliateCustomerAssignmentPolicy::class);
    }
}
