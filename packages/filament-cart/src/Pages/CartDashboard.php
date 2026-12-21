<?php

declare(strict_types=1);

namespace AIArmada\FilamentCart\Pages;

use AIArmada\Cart\Features\Snapshots\Models\CartSnapshot as Cart;
use AIArmada\CommerceSupport\Authorization\FilamentGate;
use AIArmada\CommerceSupport\Persistence\OwnerCache;
use AIArmada\FilamentCart\Support\OwnerScopedCacheContext;
use AIArmada\FilamentCart\Widgets\AbandonedCartsWidget;
use AIArmada\FilamentCart\Widgets\CartStatsWidget;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Pages\Page;
use UnitEnum;

/**
 * Cart analytics dashboard page.
 *
 * Provides an overview of cart activity and abandonment.
 */
class CartDashboard extends Page
{
    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-chart-bar';

    /** @var view-string */
    protected string $view = 'filament-cart::pages.cart-dashboard';

    protected static ?string $title = 'Cart Analytics';

    protected static ?string $slug = 'cart-dashboard';

    public static function getNavigationLabel(): string
    {
        return 'Cart Analytics';
    }

    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-cart.navigation.group');
    }

    public static function getNavigationSort(): ?int
    {
        return (int) config('filament-cart.pages.navigation_sort.dashboard');
    }

    public static function canAccess(): bool
    {
        if (! config('filament-cart.features.dashboard', true)) {
            return false;
        }

        $permission = config('filament-cart.features.monitoring_permission');

        if (! is_string($permission) || $permission === '') {
            return true;
        }

        return FilamentGate::allows($permission);
    }

    public static function getNavigationBadge(): ?string
    {
        $count = self::getAbandonedCartCount();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        $abandonedCount = self::getAbandonedCartCount();

        if ($abandonedCount >= 10) {
            return 'warning';
        }

        if ($abandonedCount >= 5) {
            return 'info';
        }

        return 'success';
    }

    protected function getHeaderWidgets(): array
    {
        $widgets = [];

        if (config('filament-cart.widgets.stats_overview', true)) {
            $widgets[] = CartStatsWidget::class;
        }

        return $widgets;
    }

    protected function getFooterWidgets(): array
    {
        $widgets = [];

        if (config('filament-cart.widgets.abandoned_carts', true) && config('cart.snapshots.abandonment_tracking', true)) {
            $widgets[] = AbandonedCartsWidget::class;
        }

        return $widgets;
    }

    private static function getAbandonedCartCount(): int
    {
        if (! class_exists(Cart::class)) {
            return 0;
        }

        $context = OwnerScopedCacheContext::for(
            'filament-cart.dashboard.abandoned-count',
            Cart::includeGlobalRecords(),
            Cart::ownerScopingEnabled(),
            Cart::resolveCurrentOwner(),
        );

        return (int) OwnerCache::remember(
            $context->owner,
            $context->key,
            30,
            fn (): int => Cart::query()->forOwner(includeGlobal: Cart::includeGlobalRecords())
                ->whereNotNull('checkout_abandoned_at')
                ->where('checkout_abandoned_at', '>=', CarbonImmutable::now()->subDay())
                ->count(),
        );
    }
}
