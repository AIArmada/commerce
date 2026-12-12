<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals;

use AIArmada\FilamentSignals\Contracts\PageMarkupFetcher;
use AIArmada\FilamentSignals\Drivers\PinnedPageMarkupFetcher;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

final class FilamentSignalsServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('filament-signals')
            ->hasConfigFile()
            ->hasViews();
    }

    public function packageRegistered(): void
    {
        $this->app->bind(PageMarkupFetcher::class, PinnedPageMarkupFetcher::class);

        $this->app->register(Features\Alerts\FeatureServiceProvider::class);
        $this->app->register(Features\Configuration\FeatureServiceProvider::class);
        $this->app->register(Features\Reporting\FeatureServiceProvider::class);

        $this->app->singleton(FilamentSignalsPlugin::class);
    }
}
