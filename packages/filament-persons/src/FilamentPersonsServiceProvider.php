<?php

declare(strict_types=1);

namespace AIArmada\FilamentPersons;

use AIArmada\CommerceSupport\Authorization\PermissionCatalog;
use AIArmada\FilamentPersons\Policies\CredentialDefinitionPolicy;
use AIArmada\FilamentPersons\Policies\PersonPolicy;
use AIArmada\FilamentPersons\Policies\TitleIssuerPolicy;
use AIArmada\FilamentPersons\Policies\TitlePolicy;
use AIArmada\FilamentPersons\Queries\LanguageOptions;
use AIArmada\FilamentPersons\Resources\CredentialDefinitionResource;
use AIArmada\FilamentPersons\Resources\PersonResource;
use AIArmada\FilamentPersons\Resources\TitleIssuerResource;
use AIArmada\FilamentPersons\Resources\TitleResource;
use Illuminate\Support\Facades\Gate;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

final class FilamentPersonsServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('filament-persons')
            ->hasConfigFile();
    }

    public function packageRegistered(): void
    {
        $this->app->singleton(FilamentPersonsPlugin::class);
        $this->app->scoped(LanguageOptions::class);
    }

    public function packageBooted(): void
    {
        Gate::policy(PersonResource::getModel(), PersonPolicy::class);
        Gate::policy(CredentialDefinitionResource::getModel(), CredentialDefinitionPolicy::class);
        Gate::policy(TitleResource::getModel(), TitlePolicy::class);
        Gate::policy(TitleIssuerResource::getModel(), TitleIssuerPolicy::class);

        if ($this->app->bound(PermissionCatalog::class)) {
            $catalog = app(PermissionCatalog::class);
            $actions = ['viewAny', 'view', 'create', 'update', 'delete', 'deleteAny', 'restore', 'forceDelete'];
            $catalog->registerModelActions(PersonResource::getModel(), $actions);
            $catalog->registerModelActions(CredentialDefinitionResource::getModel(), $actions);
            $catalog->registerModelActions(TitleResource::getModel(), $actions);
            $catalog->registerModelActions(TitleIssuerResource::getModel(), $actions);
        }
    }
}
