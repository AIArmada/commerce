<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliateNetwork\Features\Sites;

use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use AIArmada\FilamentAffiliateNetwork\Features\Sites\EntryPoints\Filament\Policies\AffiliateSitePolicy;
use AIArmada\FilamentAffiliateNetwork\Platform\FeatureModule as FeatureModuleContract;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Gate;

final class FeatureModule implements FeatureModuleContract
{
    public function register(Application $app): void {}

    public function boot(Application $app): void
    {
        Gate::policy($app->make(SitesApi::class)->siteModelClass(), AffiliateSitePolicy::class);
    }
}
