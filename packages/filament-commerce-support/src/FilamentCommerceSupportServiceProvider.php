<?php

declare(strict_types=1);

namespace AIArmada\FilamentCommerceSupport;

use AIArmada\CommerceSupport\Authorization\PermissionCatalog;
use AIArmada\CommerceSupport\Authorization\PermissionKey;
use AIArmada\CommerceSupport\Support\SettingsMigrationPath;
use AIArmada\FilamentCommerceSupport\Resources\CurrencyResource;
use AIArmada\FilamentCommerceSupport\Resources\LanguageResource;
use AIArmada\FilamentCommerceSupport\Resources\TimezoneResource;
use AIArmada\FilamentCommerceSupport\Settings\CommerceNavigationSettings;
use AIArmada\FilamentCommerceSupport\Support\NavigationConfigurator;
use Illuminate\Support\Facades\Gate;
use Laravel\Octane\Events\RequestReceived;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;
use Spatie\LaravelSettings\Events\SettingsSaved;

class FilamentCommerceSupportServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('filament-commerce-support')
            ->hasConfigFile('filament-commerce-support')
            ->hasViews('filament-commerce-support');
    }

    public function packageRegistered(): void
    {
        $this->app->singleton(FilamentCommerceSupportPlugin::class);

        $this->registerSettingsMigrationPath();
        $this->app->make('events')->listen(SettingsSaved::class, static function (SettingsSaved $event): void {
            if ($event->settings instanceof CommerceNavigationSettings) {
                NavigationConfigurator::restoreGenuineDefaults();
                NavigationConfigurator::apply();
            }
        });

        if (class_exists(RequestReceived::class)) {
            $this->app->booted(function (): void {
                $this->app->make('events')->listen(RequestReceived::class, static function (): void {
                    NavigationConfigurator::refreshForRequest();
                });
            });
        }
    }

    public function bootingPackage(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/../database/settings' => database_path('settings'),
            ], 'commerce-navigation-settings');
        }
    }

    private function registerSettingsMigrationPath(): void
    {
        SettingsMigrationPath::register($this->app, __DIR__ . '/../database/settings');
    }

    public function packageBooted(): void
    {
        Gate::policy(CurrencyResource::getModel(), Policies\CurrencyPolicy::class);
        Gate::policy(LanguageResource::getModel(), Policies\LanguagePolicy::class);
        Gate::policy(TimezoneResource::getModel(), Policies\TimezonePolicy::class);

        if ($this->app->bound(PermissionCatalog::class)) {
            $catalog = app(PermissionCatalog::class);
            $catalog->registerModelActions(CurrencyResource::getModel(), ['viewAny', 'view', 'create', 'update', 'delete']);
            $catalog->registerModelActions(LanguageResource::getModel(), ['viewAny', 'view', 'create', 'update', 'delete']);
            $catalog->registerModelActions(TimezoneResource::getModel(), ['viewAny', 'view', 'create', 'update', 'delete']);

            $navigationPermission = config('filament-commerce-support.navigation.permission');
            if (is_string($navigationPermission) && PermissionKey::isValid($navigationPermission)) {
                $catalog->registerCapability($navigationPermission, 'Manage commerce navigation', 'Commerce Support');
            }

            $exchangeRatesPermission = config('filament-commerce-support.exchange_rates.permission');
            if (is_string($exchangeRatesPermission) && PermissionKey::isValid($exchangeRatesPermission)) {
                $catalog->registerCapability($exchangeRatesPermission, 'Manage exchange rates', 'Commerce Support');
            }
        }
    }
}
