<?php

declare(strict_types=1);

namespace AIArmada\Customers\Features\Identity\Queries;

use AIArmada\Addressing\Features\AddressLifecycle\Api\AddressAdminApi;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\Customers\Data\CustomerData;
use AIArmada\Customers\Data\CustomerNoteData;
use AIArmada\Customers\Features\Identity\Actions\DeleteCustomer;
use AIArmada\Customers\Features\Identity\Actions\ManageCustomerNote;
use AIArmada\Customers\Features\Identity\Actions\MergeCustomers;
use AIArmada\Customers\Features\Identity\Actions\SaveCustomerDetails;
use AIArmada\Customers\Features\Identity\Actions\SetDefaultCustomerAddress;
use AIArmada\Customers\Features\Identity\Api\IdentityApi;
use AIArmada\Customers\Features\Identity\Models\CustomerNote;
use AIArmada\Customers\Models\Customer;

final readonly class EloquentIdentityApi implements IdentityApi
{
    public function __construct(
        private SaveCustomerDetails $customers,
        private DeleteCustomer $deleteCustomer,
        private MergeCustomers $mergeCustomersAction,
        private ManageCustomerNote $notes,
        private SetDefaultCustomerAddress $setDefaultAddress,
        private CustomerDataMapper $customerMapper,
        private CustomerNoteDataMapper $noteMapper,
        private AddressAdminApi $addressAdmin,
    ) {}

    public function customerNoteModelClass(): string
    {
        return CustomerNote::class;
    }

    public function createCustomer(array $attributes): CustomerData
    {
        return $this->customerMapper->fromCustomer($this->customers->create($attributes));
    }

    public function updateCustomer(string $customerId, array $attributes): CustomerData
    {
        return $this->customerMapper->fromCustomer(
            $this->customers->update($this->customer($customerId), $attributes)
        );
    }

    public function deleteCustomer(string $customerId): bool
    {
        return $this->deleteCustomer->execute($this->customer($customerId));
    }

    public function mergeCustomers(string $targetCustomerId, string $sourceCustomerId): CustomerData
    {
        return $this->customerMapper->fromCustomer(
            $this->mergeCustomersAction->execute($this->customer($targetCustomerId), $this->customer($sourceCustomerId))
        );
    }

    public function createCustomerNote(string $customerId, array $attributes, string | int | null $authorId = null): CustomerNoteData
    {
        return $this->noteMapper->fromCustomerNote(
            $this->notes->create($this->customer($customerId), $attributes, $authorId)
        );
    }

    public function updateCustomerNote(string $customerId, string $noteId, array $attributes): CustomerNoteData
    {
        return $this->noteMapper->fromCustomerNote(
            $this->notes->update($this->customer($customerId), $this->note($noteId), $attributes)
        );
    }

    public function deleteCustomerNote(string $customerId, string $noteId): bool
    {
        return $this->notes->delete($this->customer($customerId), $this->note($noteId));
    }

    public function setDefaultCustomerAddress(string $customerId, string $addressId, string $kind): void
    {
        $addressClass = ModelClassGuard::assertModelClass($this->addressAdmin->addressModelClass());

        $this->setDefaultAddress->execute(
            $this->customer($customerId),
            $addressClass::findOrFail($addressId),
            $kind,
        );
    }

    private function customer(string $customerId): Customer
    {
        return Customer::query()->findOrFail($customerId);
    }

    private function note(string $noteId): CustomerNote
    {
        return CustomerNote::query()->findOrFail($noteId);
    }
}
