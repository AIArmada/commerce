<?php

declare(strict_types=1);

namespace AIArmada\Customers;

use AIArmada\Customers\Models\Customer;
use AIArmada\Customers\Platform\ExtensionRegistry;
use AIArmada\Customers\Platform\FeatureCatalog;
use AIArmada\Customers\Platform\FeatureModule;
use AIArmada\Customers\Policies\CustomerPolicy;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

class CustomersServiceProvider extends PackageServiceProvider
{
    /** @var list<FeatureModule> */
    private array $modules = [];

    public function packageRegistered(): void
    {
        $catalog = FeatureCatalog::load(dirname(__DIR__), __NAMESPACE__);
        $this->app->singleton(ExtensionRegistry::class, fn ($app): ExtensionRegistry => new ExtensionRegistry($app, $catalog['extensions']));

        foreach (array_keys($catalog['features']) as $feature) {
            $module = $this->app->make(__NAMESPACE__ . '\\Features\\' . $feature . '\\FeatureModule');

            if (! $module instanceof FeatureModule) {
                throw new InvalidArgumentException('Invalid customers feature module: ' . $feature);
            }

            $module->register($this->app);
            $this->modules[] = $module;
        }
    }

    public function configurePackage(Package $package): void
    {
        $package
            ->name('customers')
            ->hasConfigFile('customers')
            ->runsMigrations()
            ->discoversMigrations()
            ->hasTranslations();
    }

    public function packageBooted(): void
    {
        foreach ($this->modules as $module) {
            $module->boot($this->app);
        }

        Gate::policy(Customer::class, CustomerPolicy::class);
    }
}
