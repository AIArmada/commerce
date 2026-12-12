<?php

declare(strict_types=1);

namespace AIArmada\FilamentContacting\Features\SocialProfiles;

use AIArmada\Contacting\Features\SocialProfiles\Models\SocialProfile;
use AIArmada\FilamentContacting\Contracts\AdminPanelContribution;
use AIArmada\FilamentContacting\Features\SocialProfiles\Policies\SocialProfilePolicy;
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
        Gate::policy(SocialProfile::class, SocialProfilePolicy::class);
    }
}
