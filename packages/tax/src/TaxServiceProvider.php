<?php

declare(strict_types=1);

namespace AIArmada\Tax;

use AIArmada\Addressing\Contracts\GeographyRemovalGuard;
use AIArmada\CommerceSupport\Authorization\PermissionCatalog;
use AIArmada\CommerceSupport\Support\SettingsMigrationPath;
use AIArmada\Tax\Authorization\TaxPermission;
use AIArmada\Tax\Commands\InstallCountryTaxCommand;
use AIArmada\Tax\Commands\ScheduleCountryTaxRateCommand;
use AIArmada\Tax\Contracts\TaxCalculatorInterface;
use AIArmada\Tax\Contracts\TaxJurisdictionPolicyInterface;
use AIArmada\Tax\Contracts\TaxZoneResolverCacheInterface;
use AIArmada\Tax\Models\TaxExemption;
use AIArmada\Tax\Queries\TaxGeographyRemovalGuard;
use AIArmada\Tax\Services\ConfiguredTaxJurisdictionPolicy;
use AIArmada\Tax\Services\RateApplier\StandardRateApplier;
use AIArmada\Tax\Services\RateApplier\TaxRateApplierInterface;
use AIArmada\Tax\Services\TaxCalculator;
use AIArmada\Tax\Services\TaxCountryRegistry;
use AIArmada\Tax\Services\ZoneResolver\CompositeZoneResolver;
use AIArmada\Tax\Services\ZoneResolver\TaxZoneResolverInterface;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

final class TaxServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('tax')
            ->hasConfigFile()
            ->runsMigrations()
            ->discoversMigrations()
            ->hasCommand(InstallCountryTaxCommand::class)
            ->hasCommand(ScheduleCountryTaxRateCommand::class);
    }

    public function packageRegistered(): void
    {
        $this->app->singleton(TaxCountryRegistry::class);
        $this->app->tag([TaxGeographyRemovalGuard::class], GeographyRemovalGuard::class);
        $this->app->scoped(TaxJurisdictionPolicyInterface::class, ConfiguredTaxJurisdictionPolicy::class);
        $this->app->scoped(TaxZoneResolverInterface::class, CompositeZoneResolver::class);
        $this->app->singleton(TaxRateApplierInterface::class, StandardRateApplier::class);

        $this->app->scoped(TaxCalculatorInterface::class, TaxCalculator::class);
        $this->app->alias(TaxCalculatorInterface::class, 'tax');

        $this->registerSettingsMigrationPath();
    }

    public function packageBooted(): void
    {
        if ($this->app->bound(PermissionCatalog::class)) {
            $catalog = $this->app->make(PermissionCatalog::class);
            $catalog->registerEnum(TaxPermission::class, 'Tax');
            $catalog->registerModelActions(TaxExemption::class, ['approve', 'reject', 'renew', 'download']);
        }

        $this->registerResolverCacheLifecycle();
    }

    public function bootingPackage(): void
    {
        TaxCountryRegistry::configuredClasses();

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/../database/settings' => database_path('settings'),
            ], 'tax-settings');
        }
    }

    private function registerResolverCacheLifecycle(): void
    {
        $clear = function (): void {
            $this->clearResolverCacheFor(TaxZoneResolverInterface::class);
        };

        $events = $this->app->make('events');

        foreach ([JobProcessed::class, JobFailed::class, JobExceptionOccurred::class] as $event) {
            $events->listen($event, $clear);
        }

        if (class_exists('Laravel\\Octane\\Events\\RequestTerminated')) {
            $events->listen('Laravel\\Octane\\Events\\RequestTerminated', $clear);
        }
    }

    private function clearResolverCacheFor(string $abstract): void
    {
        if (! app()->bound($abstract)) {
            return;
        }

        $resolver = app()->make($abstract);

        if ($resolver instanceof TaxZoneResolverCacheInterface) {
            $resolver->clearCache();
        }
    }

    private function registerSettingsMigrationPath(): void
    {
        SettingsMigrationPath::register($this->app, __DIR__ . '/../database/settings');
    }
}
