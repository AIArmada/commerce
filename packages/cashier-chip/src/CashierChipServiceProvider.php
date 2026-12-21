<?php

declare(strict_types=1);

namespace AIArmada\CashierChip;

use AIArmada\CashierChip\Authorization\CashierChipPermission;
use AIArmada\CashierChip\Billing\Cashier;
use AIArmada\CashierChip\Billing\CustomerOwnerResolver;
use AIArmada\CashierChip\Contracts\InvoiceRenderer;
use AIArmada\CashierChip\Features\Subscriptions\Models\Subscription;
use AIArmada\CashierChip\Invoices\DocsInvoiceRenderer;
use AIArmada\CashierChip\Policies\BillableCustomerPolicy;
use AIArmada\CashierChip\Policies\SubscriptionPolicy;
use AIArmada\CashierChip\Support\DefaultCustomerOwnerResolver;
use AIArmada\CommerceSupport\Authorization\PermissionCatalog;
use AIArmada\Docs\Contracts\DocServiceInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Laravel\Octane\Events\RequestReceived;
use RuntimeException;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

final class CashierChipServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('cashier-chip')
            ->hasConfigFile('cashier-chip')
            ->hasViews('cashier-chip')
            ->runsMigrations()
            ->discoversMigrations();
    }

    public function packageRegistered(): void
    {
        $this->bindInvoiceRenderer();
        $this->bindCustomerOwnerResolver();
        $this->registerFeatures();
    }

    public function packageBooted(): void
    {
        Gate::policy(Subscription::class, SubscriptionPolicy::class);

        if (Cashier::$customerModel !== Model::class) {
            Gate::policy(Cashier::$customerModel, BillableCustomerPolicy::class);
        }

        if ($this->app->bound(PermissionCatalog::class)) {
            $this->app->make(PermissionCatalog::class)->registerEnum(CashierChipPermission::class, 'Cashier Chip');
        }
    }

    public function bootingPackage(): void
    {
        $this->registerOctaneListeners();

        $this->app->booted(static function (): void {
            Cashier::rememberOctaneDefaults();
        });
    }

    private function registerFeatures(): void
    {
        $this->app->register(Features\PaymentMethods\FeatureServiceProvider::class);
        $this->app->register(Features\Subscriptions\FeatureServiceProvider::class);
    }

    protected function bindInvoiceRenderer(): void
    {
        $this->app->bind(InvoiceRenderer::class, function ($app) {
            $renderer = config('cashier-chip.invoices.renderer');

            if ($renderer && class_exists($renderer)) {
                return $app->make($renderer);
            }

            if (interface_exists(DocServiceInterface::class)) {
                return $app->make(DocsInvoiceRenderer::class);
            }

            throw new RuntimeException('Docs package is required for invoice rendering. Install aiarmada/docs.');
        });
    }

    private function bindCustomerOwnerResolver(): void
    {
        $this->app->bind(CustomerOwnerResolver::class, function ($app): CustomerOwnerResolver {
            $configured = config('cashier-chip.owner.customer_resolver');

            if (is_string($configured) && $configured !== '' && class_exists($configured)) {
                $resolved = $app->make($configured);

                if ($resolved instanceof CustomerOwnerResolver) {
                    return $resolved;
                }
            }

            return $app->make(DefaultCustomerOwnerResolver::class);
        });
    }

    private function registerOctaneListeners(): void
    {
        if (! class_exists(RequestReceived::class)) {
            return;
        }

        $this->app->make('events')->listen(RequestReceived::class, static function (): void {
            Cashier::restoreOctaneDefaults();
        });
    }
}
