<?php

declare(strict_types=1);

namespace AIArmada\FilamentEngagement;

use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

final class FilamentEngagementServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('filament-engagement')
            ->hasConfigFile();
    }

    public function packageRegistered(): void
    {
        $this->app->register(Features\Interactions\FeatureServiceProvider::class);
        $this->app->register(Features\Overview\FeatureServiceProvider::class);
        $this->app->register(Features\Reminders\FeatureServiceProvider::class);
        $this->app->register(Features\Subscriptions\FeatureServiceProvider::class);

        $this->app->singleton(FilamentEngagementPlugin::class);
    }
}
