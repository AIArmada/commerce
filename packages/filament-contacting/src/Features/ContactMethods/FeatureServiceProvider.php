<?php

declare(strict_types=1);

namespace AIArmada\FilamentContacting\Features\ContactMethods;

use AIArmada\Contacting\Features\ContactMethods\Models\ContactMethod;
use AIArmada\FilamentContacting\Features\ContactMethods\Policies\ContactMethodPolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag(\AIArmada\FilamentContacting\Features\ContactMethods\Extensions\AdminPanelContribution::class, \AIArmada\FilamentContacting\Contracts\AdminPanelContribution::class);
    }

    public function boot(): void
    {
        Gate::policy(ContactMethod::class, ContactMethodPolicy::class);
    }
}
