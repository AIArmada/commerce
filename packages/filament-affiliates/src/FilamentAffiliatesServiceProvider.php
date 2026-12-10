<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates;

use AIArmada\Affiliates\Support\Integrations\CartBridge;
use AIArmada\Affiliates\Support\Integrations\VoucherBridge;
use AIArmada\CommerceSupport\Support\SettingsMigrationPath;
use AIArmada\FilamentAffiliates\Contracts\PayoutPdfRenderer;
use AIArmada\FilamentAffiliates\Drivers\SpatiePayoutPdfRenderer;
use Filament\Facades\Filament;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

final class FilamentAffiliatesServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('filament-affiliates')
            ->hasConfigFile('filament-affiliates')
            ->hasViews();
    }

    public function packageRegistered(): void
    {
        $this->app->register(Features\Attribution\FeatureServiceProvider::class);
        $this->app->register(Features\Commissions\FeatureServiceProvider::class);
        $this->app->register(Features\Compliance\FeatureServiceProvider::class);
        $this->app->register(Features\Conversions\FeatureServiceProvider::class);
        $this->app->register(Features\Fraud\FeatureServiceProvider::class);
        $this->app->register(Features\Identity\FeatureServiceProvider::class);
        $this->app->register(Features\Payouts\FeatureServiceProvider::class);
        $this->app->register(Features\Portal\FeatureServiceProvider::class);
        $this->app->register(Features\Programs\FeatureServiceProvider::class);
        $this->app->register(Features\Reporting\FeatureServiceProvider::class);
        $this->app->register(Features\Upline\FeatureServiceProvider::class);

        $this->app->singleton(FilamentAffiliatesPlugin::class);
        $this->app->bind(PayoutPdfRenderer::class, SpatiePayoutPdfRenderer::class);
        $this->app->singleton(VoucherBridge::class);

        $this->registerSettingsMigrationPath();
    }

    private function registerSettingsMigrationPath(): void
    {
        SettingsMigrationPath::register($this->app, __DIR__ . '/../database/settings');
    }

    public function packageBooted(): void
    {
        Filament::serving(function (): void {
            if (config('filament-affiliates.integrations.filament_cart', true)) {
                app(CartBridge::class)->warm();
            }

            if (config('filament-affiliates.integrations.filament_vouchers', true)) {
                app(VoucherBridge::class)->warm();
            }
        });

    }
}
