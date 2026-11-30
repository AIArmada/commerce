<?php

declare(strict_types=1);

namespace AIArmada\FilamentContacting\Features\ContactMethods;

use AIArmada\Contacting\Features\ContactMethods\Models\ContactMethod;
use AIArmada\FilamentContacting\Features\ContactMethods\Policies\ContactMethodPolicy;
use AIArmada\FilamentContacting\Platform\FeatureModule as FeatureModuleContract;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Gate;

final class FeatureModule implements FeatureModuleContract
{
    public function register(Application $app): void {}

    public function boot(Application $app): void
    {
        Gate::policy(ContactMethod::class, ContactMethodPolicy::class);
    }
}
