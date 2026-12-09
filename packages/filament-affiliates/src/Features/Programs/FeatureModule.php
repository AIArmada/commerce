<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Programs;

use AIArmada\FilamentAffiliates\Features\Programs\EntryPoints\Filament\Policies\AffiliateProgramPolicy;
use AIArmada\FilamentAffiliates\Features\Programs\EntryPoints\Filament\Resources\AffiliateProgramResource;
use AIArmada\FilamentAffiliates\Platform\FeatureModule as FeatureModuleContract;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Gate;

final class FeatureModule implements FeatureModuleContract
{
    public function register(Application $app): void
    {
        $app->bind(Api\ProgramAdminLinks::class, Queries\ProgramResourceLinks::class);
    }

    public function boot(Application $app): void
    {
        Gate::policy(AffiliateProgramResource::getModel(), AffiliateProgramPolicy::class);
    }
}
