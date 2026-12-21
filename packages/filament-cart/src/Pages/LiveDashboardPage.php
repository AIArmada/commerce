<?php

declare(strict_types=1);

namespace AIArmada\FilamentCart\Pages;

use AIArmada\CommerceSupport\Authorization\FilamentGate;
use AIArmada\FilamentCart\Widgets\RecentActivityWidget;
use BackedEnum;
use Filament\Pages\Page;

class LiveDashboardPage extends Page
{
    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-signal';

    protected static ?string $navigationLabel = 'Live Monitor';

    protected static ?string $title = 'Live Cart Monitor';

    protected static ?string $slug = 'cart-live';

    /** @var view-string */
    protected string $view = 'filament-cart::pages.live-dashboard';

    public static function getNavigationGroup(): ?string
    {
        return config('filament-cart.navigation.group');
    }

    public static function getNavigationSort(): ?int
    {
        return (int) config('filament-cart.pages.navigation_sort.live_dashboard');
    }

    public static function canAccess(): bool
    {
        if (! config('filament-cart.features.monitoring', true)) {
            return false;
        }

        $permission = config('filament-cart.features.monitoring_permission');

        if (! is_string($permission) || $permission === '') {
            return true;
        }

        return FilamentGate::allows($permission);
    }

    public function getHeaderWidgetsColumns(): int | array
    {
        return 1;
    }

    public function getFooterWidgetsColumns(): int | array
    {
        return 2;
    }

    protected function getHeaderWidgets(): array
    {
        return [];
    }

    protected function getFooterWidgets(): array
    {
        return [
            RecentActivityWidget::class,
        ];
    }
}
