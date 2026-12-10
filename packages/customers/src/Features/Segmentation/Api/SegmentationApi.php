<?php

declare(strict_types=1);

namespace AIArmada\Customers\Features\Segmentation\Api;

use AIArmada\Customers\Data\SegmentData;

interface SegmentationApi
{
    /** @return class-string */
    public function segmentModelClass(): string;

<<<<<<< HEAD
    /** @return class-string */
    public function groupModelClass(): string;
=======
    public function customerGroupModelClass(): string;
>>>>>>> c871f1a11 (Expose customer group model class through SegmentationApi)

    /** @param array<string, mixed> $attributes */
    public function createSegment(array $attributes): SegmentData;

    /** @param array<string, mixed> $attributes */
    public function updateSegment(string $segmentId, array $attributes): SegmentData;

    public function deleteSegment(string $segmentId): bool;

    public function rebuildSegment(string $segmentId): int;

    /** @param list<string> $segmentIds */
    public function syncManualMembershipsForCustomer(string $customerId, array $segmentIds): void;

    /** @param list<string> $customerIds */
    public function syncManualMembershipsForSegment(string $segmentId, array $customerIds): void;
}
