<?php

declare(strict_types=1);

namespace AIArmada\FilamentReferences;

use AIArmada\FilamentReferences\Actions\ManageReferenceContributors;
use AIArmada\References\Actions\SyncReferenceContributors;
use Illuminate\Contracts\Foundation\Application;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

final class FilamentReferencesServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('filament-references')
            ->hasConfigFile();
    }

    public function packageRegistered(): void
    {
        $this->app->singleton(FilamentReferencesPlugin::class);
        $this->app->bind(ManageReferenceContributors::class, static fn (Application $app): ManageReferenceContributors => new ManageReferenceContributors(
            static fn (): SyncReferenceContributors => $app->make(SyncReferenceContributors::class),
        ));
    }
}
