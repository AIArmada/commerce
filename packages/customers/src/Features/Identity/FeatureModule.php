<?php

declare(strict_types=1);

namespace AIArmada\Customers\Features\Identity;

use AIArmada\Addressing\Features\AddressLifecycle\Api\AddressAdminApi;
use AIArmada\CommerceSupport\Contracts\Payment\PaymentSubjectResolverInterface;
use AIArmada\Customers\Features\Identity\Actions\CleanupCustomerDependents;
use AIArmada\Customers\Features\Identity\Actions\CreateCustomer;
use AIArmada\Customers\Features\Identity\Actions\LinkCustomerToPerson;
use AIArmada\Customers\Features\Identity\Actions\MergeCustomers;
use AIArmada\Customers\Features\Identity\Actions\SetDefaultCustomerAddress;
use AIArmada\Customers\Features\Identity\Actions\UpdateCustomerProfile;
use AIArmada\Customers\Features\Identity\Api\CustomerDependentsCleaner;
use AIArmada\Customers\Features\Identity\Api\IdentityApi;
use AIArmada\Customers\Features\Identity\EntryPoints\Policies\CustomerNotePolicy;
use AIArmada\Customers\Features\Identity\Models\CustomerNote;
use AIArmada\Customers\Features\Identity\Queries\EloquentIdentityApi;
use AIArmada\Customers\Features\Identity\Services\CustomersPaymentSubjectDriver;
use AIArmada\Customers\Platform\FeatureModule as FeatureModuleContract;
use AIArmada\Customers\Policies\AddressPolicy;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Gate;

final class FeatureModule implements FeatureModuleContract
{
    public function register(Application $app): void
    {
        $app->bind(CustomerDependentsCleaner::class, CleanupCustomerDependents::class);
        $app->bind(CreateCustomer::class);
        $app->bind(UpdateCustomerProfile::class);
        $app->bind(LinkCustomerToPerson::class);
        $app->bind(SetDefaultCustomerAddress::class);
        $app->bind(MergeCustomers::class);
        $app->bind(IdentityApi::class, EloquentIdentityApi::class);

        $app->booted(function () use ($app): void {
            $app->make(PaymentSubjectResolverInterface::class)
                ->register($app->make(CustomersPaymentSubjectDriver::class));
        });
    }

    public function boot(Application $app): void
    {
        Gate::policy(CustomerNote::class, CustomerNotePolicy::class);

        if ($app->bound(AddressAdminApi::class)) {
            Gate::policy($app->make(AddressAdminApi::class)->addressModelClass(), AddressPolicy::class);
        }
    }
}
