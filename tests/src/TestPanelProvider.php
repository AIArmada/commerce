<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests;

use AIArmada\FilamentAffiliates\FilamentAffiliates;
use AIArmada\FilamentAuthz\Resources\PermissionResource;
use AIArmada\FilamentAuthz\Resources\RoleResource;
use AIArmada\FilamentAuthz\Resources\UserResource;
use AIArmada\FilamentCart\FilamentCartPlugin;
use AIArmada\FilamentChip\Pages\AnalyticsDashboardPage;
use AIArmada\FilamentChip\Resources\BankAccountResource;
use AIArmada\FilamentChip\Resources\ClientResource;
use AIArmada\FilamentChip\Resources\CompanyStatementResource;
use AIArmada\FilamentChip\Resources\PaymentResource;
use AIArmada\FilamentChip\Resources\PurchaseResource;
use AIArmada\FilamentChip\Resources\SendInstructionResource;
use AIArmada\FilamentChip\Widgets\AccountBalanceWidget;
use AIArmada\FilamentChip\Widgets\AccountTurnoverWidget;
use AIArmada\FilamentChip\Widgets\BankAccountStatusWidget;
use AIArmada\FilamentChip\Widgets\ChipStatsWidget;
use AIArmada\FilamentChip\Widgets\PaymentMethodsWidget;
use AIArmada\FilamentChip\Widgets\PayoutAmountWidget;
use AIArmada\FilamentChip\Widgets\PayoutStatsWidget;
use AIArmada\FilamentChip\Widgets\RecentPayoutsWidget;
use AIArmada\FilamentChip\Widgets\RecentTransactionsWidget;
use AIArmada\FilamentChip\Widgets\RevenueChartWidget;
use AIArmada\FilamentChip\Widgets\TokenStatsWidget;
use AIArmada\FilamentGrowth\FilamentGrowthPlugin;
use AIArmada\FilamentRewards\FilamentRewardsPlugin;
use AIArmada\FilamentSeating\FilamentSeatingPlugin;
use AIArmada\FilamentVouchers\FilamentVouchersPlugin;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class TestPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login()
            ->colors([
                'primary' => '#6366f1',
            ])
            ->resources([
                BankAccountResource::class,
                ClientResource::class,
                CompanyStatementResource::class,
                PaymentResource::class,
                PurchaseResource::class,
                SendInstructionResource::class,
                PermissionResource::class,
                RoleResource::class,
                UserResource::class,
            ])
            ->pages([
                AnalyticsDashboardPage::class,
            ])
            ->widgets([
                AccountBalanceWidget::class,
                AccountTurnoverWidget::class,
                BankAccountStatusWidget::class,
                ChipStatsWidget::class,
                PaymentMethodsWidget::class,
                PayoutAmountWidget::class,
                PayoutStatsWidget::class,
                RecentPayoutsWidget::class,
                RecentTransactionsWidget::class,
                RevenueChartWidget::class,
                TokenStatsWidget::class,
            ])
            ->plugins([
                FilamentCartPlugin::make(),
                FilamentSeatingPlugin::make(),
                FilamentVouchersPlugin::make(),
                FilamentAffiliates::make(),
                FilamentGrowthPlugin::make(),
                FilamentRewardsPlugin::make(),
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                commerce_csrf_middleware(),
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
