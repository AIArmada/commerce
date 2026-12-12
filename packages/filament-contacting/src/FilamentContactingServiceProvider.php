<?php

declare(strict_types=1);

namespace AIArmada\FilamentContacting;

use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

final class FilamentContactingServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('filament-contacting')
            ->hasConfigFile();
    }

    public function packageRegistered(): void
    {
        $this->app->register(Features\ContactMethods\FeatureServiceProvider::class);
        $this->app->register(Features\Snapshots\FeatureServiceProvider::class);
        $this->app->register(Features\SocialProfiles\FeatureServiceProvider::class);

        $this->app->singleton(FilamentContactingPlugin::class);
    }
}
