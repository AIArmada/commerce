<?php

declare(strict_types=1);

namespace AIArmada\FilamentAddressing;

use AIArmada\CommerceSupport\Authorization\PermissionCatalog;
use AIArmada\FilamentAddressing\Resources\AddressAreaResource;
use AIArmada\FilamentAddressing\Resources\AddressCityResource;
use AIArmada\FilamentAddressing\Resources\AddressCountryResource;
use AIArmada\FilamentAddressing\Resources\AddressResource;
use AIArmada\FilamentAddressing\Resources\AddressSnapshotResource;
use AIArmada\FilamentAddressing\Resources\AddressStateResource;
use AIArmada\FilamentAddressing\Resources\PostalCodeResource;
use AIArmada\FilamentAddressing\Resources\ResolutionGapResource;
use Illuminate\Support\Facades\Gate;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

final class FilamentAddressingServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('filament-addressing')
            ->hasConfigFile();
    }

    public function packageRegistered(): void
    {
        $this->app->singleton(FilamentAddressingPlugin::class);
    }

    public function packageBooted(): void
    {
        Gate::policy(AddressResource::getModel(), Policies\AddressPolicy::class);
        Gate::policy(AddressAreaResource::getModel(), Policies\AddressAreaPolicy::class);
        Gate::policy(AddressCountryResource::getModel(), Policies\AddressCountryPolicy::class);
        Gate::policy(AddressCityResource::getModel(), Policies\AddressCityPolicy::class);
        Gate::policy(AddressStateResource::getModel(), Policies\AddressStatePolicy::class);
        Gate::policy(PostalCodeResource::getModel(), Policies\PostalCodePolicy::class);
        Gate::policy(AddressSnapshotResource::getModel(), Policies\AddressSnapshotPolicy::class);
        Gate::policy(ResolutionGapResource::getModel(), Policies\ResolutionGapPolicy::class);

        if ($this->app->bound(PermissionCatalog::class)) {
            $catalog = app(PermissionCatalog::class);
            $catalog->registerModelActions(AddressResource::getModel(), ['viewAny', 'view', 'create', 'update', 'delete']);
            $catalog->registerModelActions(AddressAreaResource::getModel(), ['viewAny', 'view', 'create', 'update', 'delete']);
            $catalog->registerModelActions(AddressCountryResource::getModel(), ['viewAny', 'view', 'create', 'update', 'delete']);
            $catalog->registerModelActions(AddressCityResource::getModel(), ['viewAny', 'view', 'create', 'update', 'delete']);
            $catalog->registerModelActions(AddressStateResource::getModel(), ['viewAny', 'view', 'create', 'update', 'delete']);
            $catalog->registerModelActions(PostalCodeResource::getModel(), ['viewAny', 'view', 'create', 'update', 'delete']);
            $catalog->registerModelActions(AddressSnapshotResource::getModel(), ['viewAny', 'view']);
            $catalog->registerModelActions(ResolutionGapResource::getModel(), ['viewAny', 'view', 'create', 'update', 'delete']);
        }
    }
}
