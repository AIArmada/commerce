<?php

declare(strict_types=1);

namespace AIArmada\FilamentVouchers;

use AIArmada\FilamentVouchers\Integrations\FilamentCartBridge;
use AIArmada\FilamentVouchers\Support\OwnerTypeRegistry;
use AIArmada\FilamentVouchers\Support\VoucherStatsAggregator;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

final class FilamentVouchersServiceProvider extends PackageServiceProvider
{
    public static string $name = 'filament-vouchers';

    public function configurePackage(Package $package): void
    {
        $package
            ->name(self::$name)
            ->hasConfigFile('filament-vouchers')
            ->hasViews('filament-vouchers');
    }

    public function packageRegistered(): void
    {
        $this->app->singleton(FilamentVouchersPlugin::class);
        $this->app->singleton(VoucherStatsAggregator::class);
        $this->app->singleton(OwnerTypeRegistry::class);
        $this->app->singleton(FilamentCartBridge::class);
    }

    public function packageBooted(): void
    {
        $this->registerLivewireComponents();

        Filament::registerRenderHook('panels::body.start', static function (): void {
        });

        Filament::serving(static function (): void {
            app(FilamentCartBridge::class)->warm();
        });
    }

    protected function registerLivewireComponents(): void
    {
        // Register all widget components with Livewire
        // Class-based components require manual registration
        Livewire::component(
            'a-i-armada.filament-vouchers.widgets.voucher-usage-timeline-widget',
            Widgets\VoucherUsageTimelineWidget::class
        );

        Livewire::component(
            'a-i-armada.filament-vouchers.widgets.voucher-cart-stats-widget',
            Widgets\VoucherCartStatsWidget::class
        );

        Livewire::component(
            'a-i-armada.filament-vouchers.widgets.quick-apply-voucher-widget',
            Widgets\QuickApplyVoucherWidget::class
        );

        Livewire::component(
            'a-i-armada.filament-vouchers.widgets.voucher-suggestions-widget',
            Widgets\VoucherSuggestionsWidget::class
        );

        Livewire::component(
            'a-i-armada.filament-vouchers.widgets.voucher-wallet-stats-widget',
            Widgets\VoucherWalletStatsWidget::class
        );

        Livewire::component(
            'a-i-armada.filament-vouchers.widgets.redemption-trend-chart',
            Widgets\RedemptionTrendChart::class
        );
    }
}
