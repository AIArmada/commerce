<?php

declare(strict_types=1);

namespace AIArmada\FilamentOrders;

use Filament\Contracts\Plugin;
use Filament\Navigation\NavigationItem;
use Filament\Panel;
use Filament\Resources\Pages\PageRegistration;
use Illuminate\Routing\Route;
use UnitEnum;

final class FilamentOrdersPlugin implements Plugin
{
    private bool $hasTimelinePage = false;

    private bool $hasFulfillmentPage = false;

    public static function make(): static
    {
        return app(static::class);
    }

    public static function get(): static
    {
        /** @var static */
        return filament(app(static::class)->getId());
    }

    public function getId(): string
    {
        return 'filament-orders';
    }

    public function timelinePage(bool $condition = true): static
    {
        $this->hasTimelinePage = $condition;

        return $this;
    }

    public function fulfillmentPage(bool $condition = true): static
    {
        $this->hasFulfillmentPage = $condition;

        return $this;
    }

    public static function optionalPage(PageRegistration $registration): PageRegistration
    {
        return new PageRegistration($registration->getPage(), static function (Panel $panel) use ($registration): ?Route {
            $plugin = $panel->getPlugins()['filament-orders'] ?? null;

            if (! $plugin instanceof self || ! in_array($registration->getPage(), $plugin->enabledPages(), true)) {
                return null;
            }

            return $registration->registerRoute($panel);
        });
    }

    /**
     * @return list<class-string<Pages\OrderTimelinePage|Pages\OrderFulfillmentPage>>
     */
    private function enabledPages(): array
    {
        $pages = [];

        if ($this->hasTimelinePage && config('filament-orders.pages.timeline', true)) {
            $pages[] = Pages\OrderTimelinePage::class;
        }

        if ($this->hasFulfillmentPage && config('filament-orders.pages.fulfillment', true)) {
            $pages[] = Pages\OrderFulfillmentPage::class;
        }

        return $pages;
    }

    public function register(Panel $panel): void
    {
        $panel
            ->resources([
                Resources\OrderResource::class,
            ])
            ->widgets([
                Widgets\OrderStatsWidget::class,
                Widgets\RecentOrdersWidget::class,
                Widgets\OrderStatusDistributionWidget::class,
            ]);

        $navigationItems = [];

        foreach ($this->enabledPages() as $page) {
            $navigationItems[] = NavigationItem::make($page::getNavigationLabel())
                ->key($page)
                ->visible(fn (): bool => Resources\OrderResource::canAccess())
                ->group(fn (): string | UnitEnum | null => $page::getNavigationGroup())
                ->icon($page::getNavigationIcon())
                ->activeIcon($page::getActiveNavigationIcon())
                ->activeWhen(fn (): bool => request()->routeIs($page::getNavigationItemActiveRoutePattern()))
                ->sort(fn (): ?int => $page::getNavigationSort())
                ->url(fn (): string => $page::getUrl());
        }

        if ($navigationItems !== []) {
            $panel->navigationItems($navigationItems);
        }
    }

    public function boot(Panel $panel): void {}
}
