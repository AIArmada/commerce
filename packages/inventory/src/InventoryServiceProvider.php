<?php

declare(strict_types=1);

namespace AIArmada\Inventory;

use AIArmada\Inventory\Platform\ExtensionRegistry;
use AIArmada\Inventory\Platform\FeatureCatalog;
use AIArmada\Inventory\Platform\FeatureModule;
use RuntimeException;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

final class InventoryServiceProvider extends PackageServiceProvider
{
    /** @var list<FeatureModule> */
    private array $modules = [];

    public function configurePackage(Package $package): void
    {
        $package
            ->name('inventory')
            ->hasConfigFile()
            ->runsMigrations()
            ->discoversMigrations();
    }

    public function packageRegistered(): void
    {
        $this->registerFeatureModules();
        $this->app->register(InventoryRelationsServiceProvider::class);
    }

    public function packageBooted(): void
    {
        foreach ($this->modules as $module) {
            $module->boot($this->app);
        }
    }

    private function registerFeatureModules(): void
    {
        $catalog = FeatureCatalog::load(dirname(__DIR__), __NAMESPACE__);
        $this->app->singleton(ExtensionRegistry::class, fn ($app): ExtensionRegistry => new ExtensionRegistry($app, $catalog['extensions']));

        foreach (array_keys($catalog['features']) as $feature) {
            $module = $this->app->make(__NAMESPACE__ . '\\Features\\' . $feature . '\\FeatureModule');

            if (! $module instanceof FeatureModule) {
                throw new RuntimeException('Invalid inventory feature module: ' . $feature);
            }

            $module->register($this->app);
            $this->modules[] = $module;
        }
    }
}
