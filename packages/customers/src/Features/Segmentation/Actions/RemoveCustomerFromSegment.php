<?php

declare(strict_types=1);

namespace AIArmada\Customers\Features\Segmentation\Actions;

use AIArmada\Customers\Features\Segmentation\Models\Segment;
use AIArmada\Customers\Features\Segmentation\Queries\LockSegmentMembership;
use AIArmada\Customers\Features\Segmentation\Support\DeferredSegmentEvents;
use AIArmada\Customers\Models\Customer;

final readonly class RemoveCustomerFromSegment
{
    public function execute(Customer $customer, Segment $segment): void
    {
        LockSegmentMembership::assertPersistedPair($customer, $segment);

        $customer->getConnection()->transaction(function () use ($customer, $segment): void {
            [$customer, $segment] = LockSegmentMembership::execute($customer, $segment);

            if ($customer->getConnection()->table('customer_segment_customer')
                ->where('customer_id', $customer->getKey())
                ->where('segment_id', $segment->id)
                ->delete() === 0) {
                return;
            }

            DeferredSegmentEvents::dispatch($customer, $segment, 'removed');
        });
    }
}
