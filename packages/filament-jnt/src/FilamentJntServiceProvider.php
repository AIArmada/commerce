<?php

declare(strict_types=1);

namespace AIArmada\FilamentJnt;

use AIArmada\CommerceSupport\Features\Webhooks\Api\ReadWebhookCalls;
use AIArmada\Jnt\Features\Orders\Models\JntOrder;
use AIArmada\Jnt\Features\Tracking\Models\JntTrackingEvent;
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
        Gate::policy(JntOrder::class, Policies\JntOrderPolicy::class);
        Gate::policy(JntTrackingEvent::class, Policies\JntTrackingEventPolicy::class);
        Gate::policy(app(ReadWebhookCalls::class)->modelClass(), Policies\JntWebhookLogPolicy::class);
    }
}
