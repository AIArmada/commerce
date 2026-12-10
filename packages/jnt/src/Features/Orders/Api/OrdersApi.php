<?php

declare(strict_types=1);

namespace AIArmada\Jnt\Features\Orders\Api;

use AIArmada\Jnt\Data\TrackingStatus;

interface OrdersApi
{
    public function orderModelClass(): string;

    /** @param array<string, mixed> $attributes */
    public function normalizedStatus(array $attributes): TrackingStatus;

    /** @param array<string, mixed> $attributes */
    public function isCancellable(array $attributes): bool;

    public function isAccessible(string $orderId, bool $exists): bool;

    public function isAccessibleForPrint(string $orderId): bool;

    /** @return list<array<string, mixed>> */
    public function itemsForOrder(string $orderId, int $limit): array;

    public function orderReferenceForWebhook(mixed $orderId, mixed $ownerType, mixed $ownerId): ?string;
}
