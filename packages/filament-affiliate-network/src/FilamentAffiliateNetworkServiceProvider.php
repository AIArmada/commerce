<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliateNetwork;

use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

final class FilamentAffiliateNetworkServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('filament-affiliate-network')
            ->hasConfigFile('filament-affiliate-network')
            ->hasViews();
    }

    public function packageRegistered(): void
    {
        $this->app->singleton(FilamentAffiliateNetworkPlugin::class);

        $this->app->register(Features\Catalog\FeatureServiceProvider::class);
        $this->app->register(Features\Dashboard\FeatureServiceProvider::class);
        $this->app->register(Features\Enrollment\FeatureServiceProvider::class);
        $this->app->register(Features\Ledger\FeatureServiceProvider::class);
        $this->app->register(Features\Postbacks\FeatureServiceProvider::class);
        $this->app->register(Features\Sites\FeatureServiceProvider::class);
    }
}
