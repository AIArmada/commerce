<?php

declare(strict_types=1);

namespace AIArmada\FilamentContacting\Features\SocialProfiles;

use AIArmada\FilamentContacting\Features\SocialProfiles\EntryPoints\Filament\Resources\SocialProfileResource;
use AIArmada\FilamentContacting\Features\SocialProfiles\Policies\SocialProfilePolicy;
use AIArmada\FilamentContacting\Platform\FeatureModule as FeatureModuleContract;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Gate;

final class FeatureModule implements FeatureModuleContract
{
    public function register(Application $app): void {}

    public function boot(Application $app): void
    {
        Gate::policy(SocialProfileResource::getModel(), SocialProfilePolicy::class);
    }
}
