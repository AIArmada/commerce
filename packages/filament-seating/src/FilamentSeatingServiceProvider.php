<?php

declare(strict_types=1);

namespace AIArmada\FilamentSeating;

use AIArmada\CommerceSupport\Authorization\PermissionCatalog;
use AIArmada\FilamentSeating\Policies\SeatMapPolicy;
use AIArmada\Seating\Features\Maps\Models\SeatMap as SeatMapModel;
use Illuminate\Support\Facades\Gate;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

final class FilamentSeatingServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('filament-seating')
            ->hasConfigFile()
            ->hasViews();
    }

    public function packageRegistered(): void
    {
        $this->app->singleton(FilamentSeatingPlugin::class);
    }

    public function packageBooted(): void
    {
        Gate::policy(SeatMapModel::class, SeatMapPolicy::class);

        if ($this->app->bound(PermissionCatalog::class)) {
            app(PermissionCatalog::class)->registerModelActions(SeatMapModel::class, ['viewAny', 'view', 'create', 'update', 'delete', 'restore', 'forceDelete']);
        }
    }
}
