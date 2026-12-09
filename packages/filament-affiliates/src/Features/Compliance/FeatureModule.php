<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Compliance;

use AIArmada\FilamentAffiliates\Features\Compliance\EntryPoints\Filament\Policies\AffiliateSupportTicketPolicy;
use AIArmada\FilamentAffiliates\Features\Compliance\EntryPoints\Filament\Policies\AffiliateTaxDocumentPolicy;
use AIArmada\FilamentAffiliates\Features\Compliance\EntryPoints\Filament\Resources\AffiliateSupportTicketResource;
use AIArmada\FilamentAffiliates\Features\Compliance\EntryPoints\Filament\Resources\AffiliateTaxDocumentResource;
use AIArmada\FilamentAffiliates\Platform\FeatureModule as FeatureModuleContract;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Gate;

final class FeatureModule implements FeatureModuleContract
{
    public function register(Application $app): void {}

    public function boot(Application $app): void
    {
        Gate::policy(AffiliateSupportTicketResource::getModel(), AffiliateSupportTicketPolicy::class);
        Gate::policy(AffiliateTaxDocumentResource::getModel(), AffiliateTaxDocumentPolicy::class);
    }
}
