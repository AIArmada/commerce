<?php

declare(strict_types=1);

namespace AIArmada\FilamentJnt;

use AIArmada\CommerceSupport\Features\Webhooks\Api\ReadWebhookCalls;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\FilamentJnt\Resources\JntOrderResource;
use AIArmada\FilamentJnt\Resources\JntTrackingEventResource;
use Illuminate\Support\Facades\Gate;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

final class FilamentJntServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('filament-jnt')
            ->hasConfigFile()
            ->hasViews();
    }

    public function packageRegistered(): void
    {
        $this->app->singleton(FilamentJntPlugin::class);
    }

    public function packageBooted(): void
    {
        Gate::policy(JntOrderResource::getModel(), Policies\JntOrderPolicy::class);
        Gate::policy(JntTrackingEventResource::getModel(), Policies\JntTrackingEventPolicy::class);
        Gate::policy(ModelClassGuard::assertModelClass(app(ReadWebhookCalls::class)->modelClass()), Policies\JntWebhookLogPolicy::class);
    }
}
