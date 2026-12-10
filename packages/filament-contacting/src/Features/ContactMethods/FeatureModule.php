<?php

declare(strict_types=1);

namespace AIArmada\FilamentContacting\Features\ContactMethods;

use AIArmada\FilamentContacting\Features\ContactMethods\Api\ContactMethodsRelationManagerAccessor;
use AIArmada\FilamentContacting\Features\ContactMethods\EntryPoints\Filament\Resources\ContactMethodResource;
use AIArmada\FilamentContacting\Features\ContactMethods\Policies\ContactMethodPolicy;
use AIArmada\FilamentContacting\Features\ContactMethods\Queries\ContactMethodsRelationManagerAccessorImpl;
use AIArmada\FilamentContacting\Platform\FeatureModule as FeatureModuleContract;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Gate;

final class FeatureModule implements FeatureModuleContract
{
    public function register(Application $app): void
    {
        $app->bind(ContactMethodsRelationManagerAccessor::class, ContactMethodsRelationManagerAccessorImpl::class);
    }

    public function boot(Application $app): void
    {
        Gate::policy(ContactMethodResource::getModel(), ContactMethodPolicy::class);
    }
}
