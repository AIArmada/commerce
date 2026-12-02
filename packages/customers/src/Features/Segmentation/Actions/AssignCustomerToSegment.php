<?php

declare(strict_types=1);

namespace AIArmada\Customers\Features\Segmentation\Actions;

use AIArmada\CommerceSupport\Support\OwnerTuple\OwnerTupleColumns;
use AIArmada\CommerceSupport\Support\OwnerTuple\OwnerTupleParser;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Customers\Features\Segmentation\Models\Segment;
use AIArmada\Customers\Features\Segmentation\Support\DeferredSegmentEvents;
use AIArmada\Customers\Models\Customer;
use InvalidArgumentException;

final class AssignCustomerToSegment
{
    public function execute(Customer $customer, Segment $segment): void
    {
        if (! $customer->exists || ! $segment->exists || $customer->getConnection() !== $segment->getConnection()) {
            throw new InvalidArgumentException('Customer and segment must be persisted on the same database connection.');
        }

        if (! $this->shareOwner($customer, $segment)) {
            throw new InvalidArgumentException('Customer and segment must share the same owner context.');
        }

        $customer->getConnection()->transaction(function () use ($customer, $segment): void {
            $customer = Customer::ownerScopeConfig()->enabled
                ? OwnerWriteGuard::findOrFailForOwner(Customer::class, $customer->getKey(), lockForUpdate: true)
                : $customer->newQuery()->whereKey($customer->getKey())->lockForUpdate()->firstOrFail();
            $segment = Segment::ownerScopeConfig()->enabled
                ? OwnerWriteGuard::findOrFailForOwner(Segment::class, $segment->getKey(), lockForUpdate: true)
                : $segment->newQuery()->whereKey($segment->getKey())->lockForUpdate()->firstOrFail();

            if (! $this->shareOwner($customer, $segment)) {
                throw new InvalidArgumentException('Customer and segment must share the same owner context.');
            }

            if ($customer->segments()->whereKey($segment->id)->exists()) {
                return;
            }

            $customer->segments()->attach($segment->id);

            DeferredSegmentEvents::dispatch($customer, $segment, 'added');
        });
    }

    private function shareOwner(Customer $customer, Segment $segment): bool
    {
        $customerOwner = OwnerTupleParser::fromRow($customer, OwnerTupleColumns::forModelClass(Customer::class));
        $segmentOwner = OwnerTupleParser::fromRow($segment, OwnerTupleColumns::forModelClass(Segment::class));

        if ($customerOwner->isExplicitGlobal() || $segmentOwner->isExplicitGlobal()) {
            return $customerOwner->isExplicitGlobal() && $segmentOwner->isExplicitGlobal();
        }

        return $customerOwner->owner_type === $segmentOwner->owner_type
            && (string) $customerOwner->owner_id === (string) $segmentOwner->owner_id;
    }
}
