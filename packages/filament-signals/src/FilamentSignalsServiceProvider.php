<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals;

use AIArmada\CommerceSupport\Filament\Assets\ContentHashedCss;
use AIArmada\CommerceSupport\Filament\Assets\ContentHashedJs;
use AIArmada\FilamentSignals\Contracts\PageMarkupFetcher;
use AIArmada\FilamentSignals\Drivers\PinnedPageMarkupFetcher;
use Filament\Support\Facades\FilamentAsset;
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

    public function packageBooted(): void
    {
        FilamentAsset::register([
            ContentHashedCss::make('signals-reporting', __DIR__ . '/../resources/css/reporting.css'),
            ContentHashedJs::make('signals-heatmaps', __DIR__ . '/../resources/js/heatmaps.js'),
        ], 'aiarmada/filament-signals');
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
