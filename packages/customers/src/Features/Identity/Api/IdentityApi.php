<?php

declare(strict_types=1);

namespace AIArmada\Customers\Features\Identity\Api;

use AIArmada\Customers\Data\CustomerData;
use AIArmada\Customers\Data\CustomerNoteData;

interface IdentityApi
{
    /** @return class-string */
    public function customerNoteModelClass(): string;

    /** @param array<string, mixed> $attributes */
    public function createCustomer(array $attributes): CustomerData;

    /** @param array<string, mixed> $attributes */
    public function updateCustomer(string $customerId, array $attributes): CustomerData;

    public function deleteCustomer(string $customerId): bool;

    public function mergeCustomers(string $targetCustomerId, string $sourceCustomerId): CustomerData;

    /** @param array<string, mixed> $attributes */
    public function createCustomerNote(string $customerId, array $attributes, string | int | null $authorId = null): CustomerNoteData;

    /** @param array<string, mixed> $attributes */
    public function updateCustomerNote(string $customerId, string $noteId, array $attributes): CustomerNoteData;

    public function deleteCustomerNote(string $customerId, string $noteId): bool;

    public function setDefaultCustomerAddress(string $customerId, string $addressId, string $kind): void;

    /**
     * @param  array<string, mixed>  $billingData
     * @param  array<string, mixed>  $shippingData
     * @return array{id: string, morph_class: string}|null
     */
    public function resolvePersistedCustomer(?string $actorType, ?string $actorId, ?string $sessionCustomerId, array $billingData, array $shippingData, ?string $ownerType, ?string $ownerId): ?array;
}
