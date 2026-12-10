<?php

declare(strict_types=1);

namespace AIArmada\Persons;

use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

final class PersonsServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('persons')
            ->hasConfigFile()
            ->runsMigrations()
            ->discoversMigrations();
    }

    public function packageRegistered(): void
    {
        $this->app->register(Features\Affiliations\FeatureServiceProvider::class);
        $this->app->register(Features\Credentials\FeatureServiceProvider::class);
        $this->app->register(Features\Identity\FeatureServiceProvider::class);
        $this->app->register(Features\Titles\FeatureServiceProvider::class);
    }
}
