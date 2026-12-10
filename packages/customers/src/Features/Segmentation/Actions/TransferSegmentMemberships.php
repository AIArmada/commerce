<?php

declare(strict_types=1);

namespace AIArmada\Customers\Features\Segmentation\Actions;

use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Customers\Models\Customer;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

final readonly class TransferSegmentMemberships
{
    public function execute(Customer $source, Customer $target): void
    {
        if (! $source->exists || ! $target->exists || $source->is($target)
            || $source->owner_type !== $target->owner_type || $source->owner_id !== $target->owner_id) {
            throw new InvalidArgumentException('Distinct persisted customers must share the same owner context.');
        }

        if (Customer::ownerScopeConfig()->enabled) {
            OwnerWriteGuard::findOrFailForOwner(Customer::class, $source->getKey());
            OwnerWriteGuard::findOrFailForOwner(Customer::class, $target->getKey());
        }

        $source->getConnection()->transaction(function () use ($source, $target): void {
            $locked = Customer::query()->whereKey([$source->getKey(), $target->getKey()])->orderBy('id')->lockForUpdate()->get();

            if ($locked->count() !== 2) {
                throw new InvalidArgumentException('Both customers must remain accessible during the transfer.');
            }

            $source = $locked->find($source->getKey());
            $target = $locked->find($target->getKey());

            if (! $source instanceof Customer || ! $target instanceof Customer
                || $source->owner_type !== $target->owner_type || $source->owner_id !== $target->owner_id) {
                throw new InvalidArgumentException('Distinct persisted customers must share the same owner context.');
            }

            $ids = [];

            foreach ($source->segments()->get() as $segment) {
                if ($segment->getAttribute('owner_type') !== $target->owner_type || $segment->getAttribute('owner_id') !== $target->owner_id) {
                    throw new InvalidArgumentException('Cannot transfer a segment outside the target owner context.');
                }

                $ids[] = $segment->getKey();
            }

            if ($ids !== []) {
                $now = CarbonImmutable::now();

                $target->getConnection()->table('customer_segment_customer')->insertOrIgnore(array_map(
                    static fn (string $segmentId): array => [
                        'segment_id' => $segmentId,
                        'customer_id' => $target->getKey(),
                        'created_at' => $now,
                        'updated_at' => $now,
                    ],
                    $ids,
                ));
            }
        });
    }
}
