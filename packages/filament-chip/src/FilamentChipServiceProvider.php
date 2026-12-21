<?php

declare(strict_types=1);

namespace AIArmada\FilamentChip;

use AIArmada\Chip\Features\Collect\Models\Client;
use AIArmada\Chip\Features\Collect\Models\Purchase;
use AIArmada\Chip\Features\Payouts\Models\BankAccount;
use AIArmada\Chip\Features\Payouts\Models\SendInstruction;
use AIArmada\Chip\Features\Statements\Models\CompanyStatement;
use AIArmada\CommerceSupport\Authorization\PermissionCatalog;
use AIArmada\FilamentChip\Policies\BankAccountPolicy;
use AIArmada\FilamentChip\Policies\ClientPolicy;
use AIArmada\FilamentChip\Policies\CompanyStatementPolicy;
use AIArmada\FilamentChip\Policies\SendInstructionPolicy;
use Illuminate\Support\Facades\Gate;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

final class FilamentChipServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('filament-chip')
            ->hasConfigFile()
            ->hasViews();
    }

    public function packageRegistered(): void
    {
        $this->app->singleton(FilamentChipPlugin::class);
    }

    public function packageBooted(): void
    {
        FilamentChipMacros::register();

        Gate::policy(Client::class, ClientPolicy::class);
        Gate::policy(BankAccount::class, BankAccountPolicy::class);
        Gate::policy(CompanyStatement::class, CompanyStatementPolicy::class);
        Gate::policy(SendInstruction::class, SendInstructionPolicy::class);

        if ($this->app->bound(PermissionCatalog::class)) {
            $catalog = app(PermissionCatalog::class);
            $actions = ['viewAny', 'view', 'create', 'update', 'delete', 'restore', 'forceDelete'];
            $catalog->registerModelActions(Purchase::class, $actions);
            $catalog->registerModelActions(Client::class, $actions);
            $catalog->registerModelActions(BankAccount::class, $actions);
            $catalog->registerModelActions(CompanyStatement::class, $actions);
            $catalog->registerModelActions(SendInstruction::class, $actions);
        }
    }
}
