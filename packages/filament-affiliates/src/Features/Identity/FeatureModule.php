<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Identity;

use AIArmada\FilamentAffiliates\Features\Identity\EntryPoints\Filament\Policies\AffiliatePolicy;
use AIArmada\FilamentAffiliates\Features\Identity\EntryPoints\Filament\Resources\AffiliateResource;
use AIArmada\FilamentAffiliates\Platform\FeatureModule as FeatureModuleContract;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Gate;

final class FeatureModule implements FeatureModuleContract
{
    public function register(Application $app): void
    {
        $app->bind(Api\AffiliateResourceAccess::class, Queries\AffiliateResourceAuthorization::class);
        $app->bind(Api\AffiliateAdminLinks::class, Queries\AffiliateResourceLinks::class);
    }

    public function boot(Application $app): void
    {
        Gate::policy(AffiliateResource::getModel(), AffiliatePolicy::class);
    }
}
