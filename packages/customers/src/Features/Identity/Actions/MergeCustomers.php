<?php

declare(strict_types=1);

namespace AIArmada\Customers\Features\Identity\Actions;

use AIArmada\Addressing\Contracts\AddressAttachmentWriter;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Contacting\Features\ContactMethods\Api\ContactMethodsApi;
use AIArmada\Contacting\Features\SocialProfiles\Api\SocialProfilesApi;
use AIArmada\Customers\Events\CustomerUpdated;
use AIArmada\Customers\Features\Identity\Models\CustomerNote;
use AIArmada\Customers\Features\Segmentation\Api\CustomerMembershipTransfer;
use AIArmada\Customers\Models\Customer;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use RuntimeException;

final readonly class MergeCustomers
{
    public function __construct(
        private ContactMethodsApi $contactMethods,
        private SocialProfilesApi $socialProfiles,
        private CustomerMembershipTransfer $membershipTransfer,
        private AddressAttachmentWriter $addresses,
    ) {}

    public function execute(Customer $target, Customer $source): Customer
    {
        if (! $target->exists || ! $source->exists || $target->is($source) || $target->getConnection() !== $source->getConnection()) {
            throw new InvalidArgumentException('Customers must be distinct persisted records.');
        }

        if (! $this->customersShareOwnerContext($source, $target)) {
            throw new InvalidArgumentException('Cannot merge customers across different owner contexts.');
        }

        if (Customer::ownerScopeConfig()->enabled) {
            OwnerWriteGuard::findOrFailForOwner(Customer::class, $source->getKey());
            OwnerWriteGuard::findOrFailForOwner(Customer::class, $target->getKey());
        }

        $owner = OwnerContext::fromTypeAndIdOrFail($source->owner_type, $source->owner_id);

        return OwnerContext::withOwner($owner, function () use ($source, $target): Customer {
            $source->getConnection()->transaction(function () use ($source, $target): void {
                $locked = $source->newQuery()
                    ->whereKey([$source->getKey(), $target->getKey()])
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                $source = $locked->find($source->getKey());
                $target = $locked->find($target->getKey());

                if (! $source instanceof Customer || ! $target instanceof Customer
                    || ! $this->customersShareOwnerContext($source, $target)) {
                    throw new InvalidArgumentException('Both customers must remain accessible in the same owner context.');
                }

                if (Customer::ownerScopeConfig()->enabled) {
                    OwnerWriteGuard::findOrFailForOwner(Customer::class, $source->getKey());
                    OwnerWriteGuard::findOrFailForOwner(Customer::class, $target->getKey());
                }

                $this->assertNotesShareOwner($source, $target);

                $this->moveAddresses($source, $target);
                $this->moveContactMethods($source, $target);
                $this->moveSocialProfiles($source, $target);
                $this->membershipTransfer->transfer((string) $source->getKey(), (string) $target->getKey());
                $this->moveNotes($source, $target);

                if (! empty($source->metadata) && empty($target->metadata)) {
                    $target->metadata = $source->metadata;
                    if (! $target->save()) {
                        throw new RuntimeException('Customer merge metadata persistence was cancelled.');
                    }
                }

                if (! $source->delete()) {
                    throw new RuntimeException('Customer deletion was cancelled.');
                }
            });

            $mergedCustomer = $target->refresh();
            event(new CustomerUpdated($mergedCustomer));

            return $mergedCustomer;
        });
    }

    private function moveAddresses(Customer $source, Customer $target): void
    {
        $targetHasPrimary = [
            'billing' => $target->primaryAddress('billing') !== null,
            'shipping' => $target->primaryAddress('shipping') !== null,
        ];

        $source->loadMissing('addresses');

        foreach ($source->addresses as $address) {
            $pivot = $address->getRelation('pivot');

            if (! $pivot instanceof Model) {
                continue;
            }

            $type = (string) $pivot->getAttribute('type');
            $targetHasPrimary[$type] ??= $target->primaryAddress($type) !== null;

            $duplicate = $this->findDuplicateAddress($target, $address, $type);

            if ($duplicate !== null) {
                if ((bool) $pivot->getAttribute('is_primary') && ! $targetHasPrimary[$type]) {
                    $this->addresses->setPrimary(
                        (string) $duplicate->getKey(),
                        $target->getMorphClass(),
                        (string) $target->getKey(),
                        $type,
                    );
                    $target->unsetRelation('addresses');
                    $target->unsetRelation('addressAttachments');
                    $targetHasPrimary[$type] = true;
                }

                continue;
            }

            $isPrimary = (bool) $pivot->getAttribute('is_primary') && ! $targetHasPrimary[$type];

            $this->addresses->attach(
                (string) $address->getKey(),
                $target->getMorphClass(),
                (string) $target->getKey(),
                $type,
                $isPrimary,
                $this->stringAttribute($pivot, 'label') ?? $this->stringAttribute($address, 'label'),
            );
            $target->unsetRelation('addresses');
            $target->unsetRelation('addressAttachments');

            if ($isPrimary) {
                $targetHasPrimary[$type] = true;
            }
        }
    }

    private function findDuplicateAddress(Customer $customer, Model $address, string $type): ?Model
    {
        $countryCode = $this->resolveAddressCountryCode($address);

        $query = $customer->addresses()
            ->wherePivot('type', $type)
            ->where('line1', $address->getAttribute('line1'))
            ->where('city', $address->getAttribute('city'))
            ->where('postcode', $address->getAttribute('postcode'));

        if ($countryCode === null) {
            $query->whereNull('country_code');
        } else {
            $query->where('country_code', $countryCode);
        }

        if ($this->stringAttribute($address, 'line2') === null) {
            $query->whereNull('line2');
        } else {
            $query->where('line2', $address->getAttribute('line2'));
        }

        if ($this->stringAttribute($address, 'state') === null) {
            $query->whereNull('state');
        } else {
            $query->where('state', $address->getAttribute('state'));
        }

        return $query->first();
    }

    private function moveContactMethods(Customer $source, Customer $target): void
    {
        $source->loadMissing('contactMethods');

        foreach ($source->contactMethods as $contactMethod) {
            $this->contactMethods->moveContactMethod(
                (string) $contactMethod->getKey(),
                $target->getMorphClass(),
                (string) $target->getKey(),
            );
        }
    }

    private function moveSocialProfiles(Customer $source, Customer $target): void
    {
        $source->loadMissing('socialProfiles');

        foreach ($source->socialProfiles as $socialProfile) {
            $this->socialProfiles->moveSocialProfile(
                (string) $socialProfile->getKey(),
                $target->getMorphClass(),
                (string) $target->getKey(),
            );
        }
    }

    private function assertNotesShareOwner(Customer $source, Customer $target): void
    {
        $notes = CustomerNote::query()
            ->withoutOwnerScope()
            ->where('customer_id', $source->getKey())
            ->cursor();

        foreach ($notes as $note) {
            if (! $this->noteSharesOwnerWithTarget($note, $target)) {
                throw new InvalidArgumentException('Cannot merge customers with notes outside the target owner context.');
            }
        }
    }

    private function moveNotes(Customer $source, Customer $target): void
    {
        CustomerNote::query()
            ->where('customer_id', $source->getKey())
            ->update(['customer_id' => $target->getKey()]);
    }

    private function noteSharesOwnerWithTarget(Model $note, Customer $target): bool
    {
        $noteOwnerType = $note->getAttribute('owner_type');
        $noteOwnerId = $note->getAttribute('owner_id');

        if ($target->owner_type === null && $target->owner_id === null) {
            return $noteOwnerType === null && $noteOwnerId === null;
        }

        return $noteOwnerType === $target->owner_type
            && (string) $noteOwnerId === (string) $target->owner_id;
    }

    private function resolveAddressCountryCode(Model $address): ?string
    {
        $countryCode = $this->cleanString($address->getAttribute('country_code'))
            ?? $this->cleanString($address->getAttribute('country'));

        return $countryCode === null ? null : mb_strtoupper($countryCode);
    }

    private function stringAttribute(Model $model, string $key): ?string
    {
        $value = $model->getAttribute($key);

        return is_string($value) ? $value : null;
    }

    private function cleanString(mixed $value): ?string
    {
        if ($value === null || ! is_scalar($value)) {
            return null;
        }

        $value = mb_trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function customersShareOwnerContext(Customer $source, Customer $target): bool
    {
        if ($source->owner_type === null && $source->owner_id === null) {
            return $target->owner_type === null && $target->owner_id === null;
        }

        return $source->owner_type === $target->owner_type
            && (string) $source->owner_id === (string) $target->owner_id;
    }
}
