<?php

declare(strict_types=1);

namespace AIArmada\FilamentInventory;

use AIArmada\FilamentInventory\Persistence\InventoryStatsCache;
use AIArmada\FilamentInventory\Policies\InventoryAllocationPolicy;
use AIArmada\FilamentInventory\Policies\InventoryLevelPolicy;
use AIArmada\FilamentInventory\Policies\InventoryReorderSuggestionPolicy;
use AIArmada\FilamentInventory\Queries\InventoryStatsAggregator;
use AIArmada\FilamentInventory\Resources\InventoryAllocationResource;
use AIArmada\FilamentInventory\Resources\InventoryLevelResource;
use AIArmada\FilamentInventory\Resources\InventoryLocationResource;
use AIArmada\FilamentInventory\Widgets\InventoryStatsWidget;
use AIArmada\FilamentInventory\Widgets\LowInventoryAlertsWidget;
use AIArmada\Inventory\Features\Replenishment\Api\ReplenishmentApi;
use AIArmada\Inventory\Features\Stock\Api\StockApi;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

final class FilamentInventoryServiceProvider extends PackageServiceProvider
{
    public static string $name = 'filament-inventory';

    public function configurePackage(Package $package): void
    {
        $package
            ->name(self::$name)
            ->hasConfigFile('filament-inventory');
    }

    public function packageRegistered(): void
    {
        $this->app->singleton(FilamentInventoryPlugin::class);
        $this->app->singleton(InventoryStatsAggregator::class);
    }

    public function packageBooted(): void
    {
        $registerInventoryHooks = function (): void {
            Gate::policy(InventoryLevelResource::getModel(), InventoryLevelPolicy::class);
            Gate::policy(InventoryAllocationResource::getModel(), InventoryAllocationPolicy::class);
            Gate::policy(app(ReplenishmentApi::class)->inventoryReorderSuggestionModelClass(), InventoryReorderSuggestionPolicy::class);

            foreach (app(StockApi::class)->stockEventClasses() as $event) {
                Event::listen($event, static function (): void {
                    app(InventoryStatsCache::class)->clearCache();
                });
            }

            $levelModel = InventoryLevelResource::getModel();
            $levelModel::saved(static function (): void {
                app(InventoryStatsCache::class)->clearCache();
            });
            $levelModel::deleted(static function (): void {
                app(InventoryStatsCache::class)->clearCache();
            });

            $locationModel = InventoryLocationResource::getModel();
            $locationModel::saved(static function (): void {
                app(InventoryStatsCache::class)->clearCache();
            });
            $locationModel::deleted(static function (): void {
                app(InventoryStatsCache::class)->clearCache();
            });
        };

        if ($this->app->bound(StockApi::class) && $this->app->bound(ReplenishmentApi::class)) {
            $registerInventoryHooks();
        } else {
            $this->app->afterResolving(StockApi::class, static function () use ($registerInventoryHooks): void {
                $registerInventoryHooks();
            });
        }

        Livewire::component('a-i-armada.filament-inventory.widgets.inventory-stats-widget', InventoryStatsWidget::class);
        Livewire::component('a-i-armada.filament-inventory.widgets.low-inventory-alerts-widget', LowInventoryAlertsWidget::class);

        Filament::registerRenderHook('panels::body.start', static function (): void {});
    }
}
