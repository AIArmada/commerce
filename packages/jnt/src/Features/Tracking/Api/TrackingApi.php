<?php

declare(strict_types=1);

namespace AIArmada\Jnt\Features\Tracking\Api;

use AIArmada\Jnt\Data\TrackingStatus;

interface TrackingApi
{
    public function trackingEventModelClass(): string;

    /** @param array<string, mixed> $attributes */
    public function normalizedStatus(array $attributes): TrackingStatus;

    /** @return list<array<string, mixed>> */
    public function eventsForOrder(string $orderId, int $limit): array;
}
