<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use AIArmada\FilamentAffiliates\Features\Reporting\EntryPoints\Filament\Widgets\AffiliateStatsWidget;
use AIArmada\FilamentCart\Widgets\AbandonedCartsWidget;
use AIArmada\FilamentCart\Widgets\CartStatsWidget;
use AIArmada\FilamentChip\Widgets\ChipStatsWidget;
use AIArmada\FilamentChip\Widgets\RecentTransactionsWidget;
use AIArmada\FilamentDocs\Widgets\DocStatsWidget;
use AIArmada\FilamentGrowth\Widgets\ExperimentWinnersWidget;
use AIArmada\FilamentGrowth\Widgets\GrowthStatsWidget;
use AIArmada\FilamentInventory\Widgets\InventoryStatsWidget;
use AIArmada\FilamentInventory\Widgets\LowInventoryAlertsWidget;
use AIArmada\FilamentJnt\Widgets\JntStatsWidget;
use AIArmada\FilamentPromotions\Widgets\PromotionStatsWidget;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Widgets\EventTrendWidget;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Widgets\SignalsStatsWidget;
use AIArmada\FilamentVouchers\Widgets\VoucherStatsWidget;
use App\Filament\Widgets\LatestOrders;
use App\Filament\Widgets\RevenueChart;
use App\Filament\Widgets\TopAffiliates;
use BackedEnum;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Support\Icons\Heroicon;

/**
 * 🎭 COMMERCE DEMO DASHBOARD
 *
 * The ultimate command center showcasing ALL AIArmada Commerce packages:
 * - Cart & Checkout
 * - Vouchers & Gift Cards
 * - Inventory (multi-location)
 * - Affiliates & Commissions
 * - CHIP Payments
 * - J&T Shipping
 * - Cashier Subscriptions
 */
final class Dashboard extends BaseDashboard
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::Home;

    protected static ?int $navigationSort = -2;

    protected int|string|array $columns = [
        'default' => 1,
        'sm' => 2,
        'md' => 3,
        'lg' => 4,
        'xl' => 6,
        '2xl' => 8,
    ];

    public function getTitle(): string
    {
        return '🎭 Commerce Command Center';
    }

    public function getHeading(): string
    {
        return '🎭 Commerce Command Center';
    }

    public function getSubheading(): ?string
    {
        return 'Real-time overview of your commerce ecosystem — Cart • Checkout • Signals • Growth • Payments • Shipping';
    }

    public function getWidgets(): array
    {
        return [
            RevenueChart::class,
            LatestOrders::class,

            InventoryStatsWidget::class,
            LowInventoryAlertsWidget::class,

            VoucherStatsWidget::class,
            PromotionStatsWidget::class,
            DocStatsWidget::class,
            SignalsStatsWidget::class,
            EventTrendWidget::class,

            AffiliateStatsWidget::class,
            TopAffiliates::class,

            GrowthStatsWidget::class,
            ExperimentWinnersWidget::class,

            ChipStatsWidget::class,
            RecentTransactionsWidget::class,

            JntStatsWidget::class,

            CartStatsWidget::class,
            AbandonedCartsWidget::class,
        ];
    }
}
