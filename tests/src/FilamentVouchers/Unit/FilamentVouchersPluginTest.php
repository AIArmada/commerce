<?php

declare(strict_types=1);

use AIArmada\FilamentVouchers\FilamentVouchersPlugin;
use AIArmada\FilamentVouchers\Pages\StackingConfigurationPage;
use AIArmada\FilamentVouchers\Pages\TargetingConfigurationPage;
use AIArmada\FilamentVouchers\Resources\VoucherResource;
use AIArmada\FilamentVouchers\Resources\VoucherUsageResource;
use AIArmada\FilamentVouchers\Resources\VoucherWalletResource;
use AIArmada\FilamentVouchers\Widgets\RedemptionTrendChart;
use AIArmada\FilamentVouchers\Widgets\VoucherStatsWidget;
use Filament\Panel;

it('registers voucher resources, pages, and widgets', function (): void {
    $panel = Panel::make();

    (new FilamentVouchersPlugin)->register($panel);

    expect($panel->getResources())->toBe([
        VoucherResource::class,
        VoucherUsageResource::class,
        VoucherWalletResource::class,
    ]);
    expect($panel->getPages())->toBe([
        StackingConfigurationPage::class,
        TargetingConfigurationPage::class,
    ]);
    expect(array_values($panel->getWidgets()))->toEqualCanonicalizing([
        VoucherStatsWidget::class,
        RedemptionTrendChart::class,
    ]);
});
