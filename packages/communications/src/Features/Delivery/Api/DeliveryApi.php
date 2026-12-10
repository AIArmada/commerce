<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\Delivery\Api;

interface DeliveryApi
{
    /** @return class-string */
    public function deliveryModelClass(): string;

    /** @return class-string */
    public function eventModelClass(): string;

    public function retryDelivery(string $deliveryId, mixed $actor): string;

    /** @return array{pending: int, sent: int, delivered: int, failed: int, suppressed: int} */
    public function deliveryStatusTotals(): array;
}
