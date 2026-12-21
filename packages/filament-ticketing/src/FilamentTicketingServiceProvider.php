<?php

declare(strict_types=1);

namespace AIArmada\FilamentTicketing;

use AIArmada\CommerceSupport\Authorization\PermissionCatalog;
use AIArmada\FilamentTicketing\Policies\PassHolderPolicy;
use AIArmada\FilamentTicketing\Policies\PassPolicy;
use AIArmada\FilamentTicketing\Policies\PassTransferPolicy;
use AIArmada\FilamentTicketing\Policies\TicketTypePolicy;
use AIArmada\Ticketing\Features\Passes\Models\Pass;
use AIArmada\Ticketing\Features\Passes\Models\PassHolder;
use AIArmada\Ticketing\Features\Passes\Models\PassTransfer;
use AIArmada\Ticketing\Features\TicketTypes\Models\TicketType;
use Illuminate\Support\Facades\Gate;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

final class FilamentTicketingServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('filament-ticketing')
            ->hasConfigFile();
    }

    public function packageRegistered(): void
    {
        $this->app->singleton(FilamentTicketingPlugin::class);
    }

    public function packageBooted(): void
    {
        Gate::policy(TicketType::class, TicketTypePolicy::class);
        Gate::policy(PassHolder::class, PassHolderPolicy::class);
        Gate::policy(PassTransfer::class, PassTransferPolicy::class);

        $this->app->booted(static function (): void {
            Gate::policy(Pass::class, PassPolicy::class);
        });

        if ($this->app->bound(PermissionCatalog::class)) {
            $catalog = app(PermissionCatalog::class);
            $actions = ['viewAny', 'view', 'create', 'update', 'delete', 'restore', 'forceDelete'];
            $catalog->registerModelActions(Pass::class, $actions);
            $catalog->registerModelActions(TicketType::class, $actions);
            $catalog->registerModelActions(PassHolder::class, $actions);
            $catalog->registerModelActions(PassTransfer::class, $actions);
        }
    }
}
