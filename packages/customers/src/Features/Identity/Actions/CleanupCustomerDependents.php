<?php

declare(strict_types=1);

namespace AIArmada\Customers\Features\Identity\Actions;

use AIArmada\Addressing\Contracts\AddressAttachmentWriter;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Contacting\Features\ContactMethods\Api\ContactMethodsApi;
use AIArmada\Contacting\Features\SocialProfiles\Api\SocialProfilesApi;
use AIArmada\Customers\Features\Identity\Api\CustomerDependentsCleaner;
use AIArmada\Customers\Features\Identity\Models\CustomerNote;
use AIArmada\Customers\Features\Segmentation\Api\CustomerMembershipCleaner;
use AIArmada\Customers\Models\Customer;
use RuntimeException;

final readonly class CleanupCustomerDependents implements CustomerDependentsCleaner
{
    public function __construct(
        private AddressAttachmentWriter $addresses,
        private CustomerMembershipCleaner $memberships,
        private ContactMethodsApi $contactMethods,
        private SocialProfilesApi $socialProfiles,
    ) {}

    public function cleanup(string $customerId): void
    {
        $customer = Customer::query()->findOrFail($customerId);

        if (Customer::ownerScopeConfig()->enabled) {
            OwnerWriteGuard::findOrFailForOwner(Customer::class, $customerId);
        }

        $customer->getConnection()->transaction(function () use ($customer, $customerId): void {
            $this->addresses->detachAll($customer->getMorphClass(), $customerId);
            CustomerNote::query()->where('customer_id', $customerId)->delete();
            $this->memberships->cleanup($customerId);

            foreach ($customer->contactMethods()->orderBy('id')->pluck('id')->all() as $contactMethodId) {
                if (! $this->contactMethods->deleteContactMethod((string) $contactMethodId)) {
                    throw new RuntimeException('Customer dependent deletion was cancelled.');
                }
            }

            foreach ($customer->socialProfiles()->orderBy('id')->pluck('id')->all() as $socialProfileId) {
                if (! $this->socialProfiles->deleteSocialProfile((string) $socialProfileId)) {
                    throw new RuntimeException('Customer dependent deletion was cancelled.');
                }
            }

            foreach ($customer->media()->distinct()->pluck('collection_name')->all() as $collection) {
                $customer->clearMediaCollection((string) $collection);
            }

            if ($customer->media()->exists()) {
                throw new RuntimeException('Customer dependent deletion was cancelled.');
            }
        });
    }
}
