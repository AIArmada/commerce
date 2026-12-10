<?php

declare(strict_types=1);

namespace AIArmada\FilamentContacting\Features\SocialProfiles;

use AIArmada\Contacting\Features\SocialProfiles\Models\SocialProfile;
use AIArmada\FilamentContacting\Features\SocialProfiles\Policies\SocialProfilePolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag(\AIArmada\FilamentContacting\Features\SocialProfiles\Extensions\AdminPanelContribution::class, \AIArmada\FilamentContacting\Contracts\AdminPanelContribution::class);
    }

    public function boot(): void
    {
        Gate::policy(SocialProfile::class, SocialProfilePolicy::class);
    }
}
