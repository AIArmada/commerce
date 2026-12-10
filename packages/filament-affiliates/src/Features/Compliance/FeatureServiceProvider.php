<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Compliance;

use AIArmada\Affiliates\Features\Support\Models\AffiliateSupportTicket;
use AIArmada\Affiliates\Features\Tax\Models\AffiliateTaxDocument;
use AIArmada\FilamentAffiliates\Contracts\AdminPanelContribution;
use AIArmada\FilamentAffiliates\Features\Compliance\EntryPoints\Filament\Policies\AffiliateSupportTicketPolicy;
use AIArmada\FilamentAffiliates\Features\Compliance\EntryPoints\Filament\Policies\AffiliateTaxDocumentPolicy;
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
        Gate::policy(AffiliateSupportTicket::class, AffiliateSupportTicketPolicy::class);
        Gate::policy(AffiliateTaxDocument::class, AffiliateTaxDocumentPolicy::class);
    }
}
