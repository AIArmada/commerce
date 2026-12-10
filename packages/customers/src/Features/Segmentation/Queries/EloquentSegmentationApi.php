<?php

declare(strict_types=1);

namespace AIArmada\Customers\Features\Segmentation\Queries;

use AIArmada\Customers\Data\SegmentData;
use AIArmada\Customers\Features\Segmentation\Actions\RebuildAllSegments;
use AIArmada\Customers\Features\Segmentation\Actions\SaveSegment;
use AIArmada\Customers\Features\Segmentation\Actions\SyncManualSegmentMemberships;
use AIArmada\Customers\Features\Segmentation\Api\SegmentationApi;
use AIArmada\Customers\Features\Segmentation\Models\CustomerGroup;
use AIArmada\Customers\Features\Segmentation\Models\Segment;
use AIArmada\Customers\Models\Customer;

final readonly class EloquentSegmentationApi implements SegmentationApi
{
    public function __construct(
        private SaveSegment $segments,
        private RebuildAllSegments $rebuildSegments,
        private SyncManualSegmentMemberships $syncMemberships,
        private SegmentDataMapper $mapper,
    ) {}

    public function segmentModelClass(): string
    {
        return Segment::class;
    }

    public function customerGroupModelClass(): string
    {
        return CustomerGroup::class;
    }

    public function createSegment(array $attributes): SegmentData
    {
        return $this->mapper->fromSegment($this->segments->create($attributes));
    }

    public function updateSegment(string $segmentId, array $attributes): SegmentData
    {
        return $this->mapper->fromSegment(
            $this->segments->update($this->segment($segmentId), $attributes)
        );
    }

    public function deleteSegment(string $segmentId): bool
    {
        return $this->segments->delete($this->segment($segmentId));
    }

    public function rebuildSegment(string $segmentId): int
    {
        return $this->rebuildSegments->rebuildSegment($this->segment($segmentId));
    }

    public function syncManualMembershipsForCustomer(string $customerId, array $segmentIds): void
    {
        $this->syncMemberships->forCustomer(Customer::query()->findOrFail($customerId), $segmentIds);
    }

    public function syncManualMembershipsForSegment(string $segmentId, array $customerIds): void
    {
        $this->syncMemberships->forSegment($this->segment($segmentId), $customerIds);
    }

    private function segment(string $segmentId): Segment
    {
        return Segment::query()->findOrFail($segmentId);
    }
}
