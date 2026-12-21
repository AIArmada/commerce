<?php

declare(strict_types=1);

namespace AIArmada\FilamentContacting;

use AIArmada\CommerceSupport\Authorization\PermissionCatalog;
use AIArmada\Contacting\Features\ContactMethods\Models\ContactMethod;
use AIArmada\Contacting\Features\Snapshots\Models\ContactSnapshot;
use AIArmada\Contacting\Features\SocialProfiles\Models\SocialProfile;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

final class FilamentContactingServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('filament-contacting')
            ->hasConfigFile();
    }

    public function packageRegistered(): void
    {
        $this->app->register(Features\ContactMethods\FeatureServiceProvider::class);
        $this->app->register(Features\Snapshots\FeatureServiceProvider::class);
        $this->app->register(Features\SocialProfiles\FeatureServiceProvider::class);

        $this->app->singleton(FilamentContactingPlugin::class);
    }

    public function packageBooted(): void
    {
        if ($this->app->bound(PermissionCatalog::class)) {
            $catalog = app(PermissionCatalog::class);
            $catalog->registerModelActions(ContactMethod::class, ['viewAny', 'view', 'create', 'update', 'delete', 'export']);
            $catalog->registerModelActions(ContactSnapshot::class, ['viewAny', 'view', 'export']);
            $catalog->registerModelActions(SocialProfile::class, ['viewAny', 'view', 'create', 'update', 'delete', 'export']);
        }
    }
}
