<?php

declare(strict_types=1);

namespace AIArmada\Customers\Features\Segmentation\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Customers\Features\Segmentation\Models\Segment;
use AIArmada\Customers\Models\Customer;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;

final readonly class SyncManualSegmentMemberships
{
    /** @param list<string> $ids */
    public function forCustomer(Customer $customer, array $ids): void
    {
        $customer->getConnection()->transaction(function () use ($customer, $ids): void {
            $owner = $this->ownerFor($customer);
            $customer = Customer::query()->whereKey($customer->getKey())->lockForUpdate()->firstOrFail();
            $allowed = Segment::query()->forOwner($owner, includeGlobal: false)
                ->manual()->whereKey($ids)->pluck('id')->all();

            if (array_diff($ids, $allowed) !== []) {
                throw new AuthorizationException('Only manual segments in the current owner scope may be assigned.');
            }

            $current = $customer->segments()->where('is_automatic', false)->pluck('id')->all();
            $removed = array_values(array_diff($current, $allowed));
            $added = array_values(array_diff($allowed, $current));

            $connection = $customer->getConnection();

            if ($removed !== []) {
                $connection->table('customer_segment_customer')
                    ->where('customer_id', $customer->getKey())
                    ->whereIn('segment_id', $removed)
                    ->delete();
            }

            if ($added !== []) {
                $now = CarbonImmutable::now();

                $connection->table('customer_segment_customer')->insertOrIgnore(array_map(
                    static fn (string $segmentId): array => [
                        'segment_id' => $segmentId,
                        'customer_id' => $customer->getKey(),
                        'created_at' => $now,
                        'updated_at' => $now,
                    ],
                    $added,
                ));
            }
        });
    }

    /** @param list<string> $ids */
    public function forSegment(Segment $segment, array $ids): void
    {
        $segment->getConnection()->transaction(function () use ($segment, $ids): void {
            $owner = $this->ownerFor($segment);
            $segment = Segment::query()->whereKey($segment->getKey())->lockForUpdate()->firstOrFail();

            if ($segment->is_automatic) {
                throw new AuthorizationException('Automatic segment memberships cannot be edited manually.');
            }

            $allowed = Customer::query()->forOwner($owner, includeGlobal: false)
                ->whereKey($ids)->pluck('id')->all();

            if (array_diff($ids, $allowed) !== []) {
                throw new AuthorizationException('Only customers in the current owner scope may be assigned.');
            }

            $current = $segment->customers()->pluck('id')->all();
            $removed = array_values(array_diff($current, $allowed));
            $added = array_values(array_diff($allowed, $current));
            $connection = $segment->getConnection();

            if ($removed !== []) {
                $connection->table('customer_segment_customer')
                    ->where('segment_id', $segment->getKey())
                    ->whereIn('customer_id', $removed)
                    ->delete();
            }

            if ($added !== []) {
                $now = CarbonImmutable::now();

                $connection->table('customer_segment_customer')->insertOrIgnore(array_map(
                    static fn (string $customerId): array => [
                        'segment_id' => $segment->getKey(),
                        'customer_id' => $customerId,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ],
                    $added,
                ));
            }
        });
    }

    private function ownerFor(Customer | Segment $record): ?Model
    {
        if ($record::ownerScopeConfig()->enabled) {
            $record = OwnerWriteGuard::findOrFailForOwner($record::class, $record->getKey());
        }

        return OwnerContext::fromTypeAndId($record->owner_type, $record->owner_id);
    }
}
