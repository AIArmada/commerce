<?php

declare(strict_types=1);

namespace AIArmada\Customers\Features\Identity\Actions;

use AIArmada\Addressing\Contracts\AddressAttachmentWriter;
use AIArmada\Customers\Models\Customer;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use LogicException;

final readonly class SetDefaultCustomerAddress
{
    public function __construct(
        private AddressAttachmentWriter $addresses,
    ) {}

    public function execute(Customer $customer, Model $address, string $kind): void
    {
        $type = match ($kind) {
            'billing', 'shipping' => $kind,
            default => throw new InvalidArgumentException('Customer address default kind must be billing or shipping.'),
        };

        if (! $address->exists) {
            throw new LogicException('Only persisted addresses can be made default.');
        }

        if (! $this->shareOwner($customer, $address)) {
            throw new InvalidArgumentException('Customer and address must share the same owner context.');
        }

        $isAttached = $customer->addresses()
            ->whereKey($address->getKey())
            ->wherePivot('type', $type)
            ->exists();

        if (! $isAttached) {
            $label = $address->getAttribute('label');

            $this->addresses->attach(
                (string) $address->getKey(),
                $customer->getMorphClass(),
                (string) $customer->getKey(),
                $type,
                true,
                is_string($label) ? $label : null,
            );
            $customer->unsetRelation('addresses');
            $customer->unsetRelation('addressAttachments');

            return;
        }

        $this->addresses->setPrimary(
            (string) $address->getKey(),
            $customer->getMorphClass(),
            (string) $customer->getKey(),
            $type,
        );
        $customer->unsetRelation('addresses');
        $customer->unsetRelation('addressAttachments');
    }

    private function shareOwner(Customer $customer, Model $address): bool
    {
        $addressOwnerType = $address->getAttribute('owner_type');
        $addressOwnerId = $address->getAttribute('owner_id');

        if ($customer->owner_type === null && $customer->owner_id === null) {
            return $addressOwnerType === null && $addressOwnerId === null;
        }

        return $addressOwnerType === $customer->owner_type
            && (string) $addressOwnerId === (string) $customer->owner_id;
    }
}
