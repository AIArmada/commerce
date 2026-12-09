<?php

declare(strict_types=1);

namespace AIArmada\Shipping\Features\Shipments\Api;

interface ShipmentsApi
{
    public function shipmentModelClass(): string;

    /** @return array<string, string> */
    public function carrierOptions(): array;

    /** @return array<string, string> */
    public function statusOptions(): array;

    public function pendingStatusValue(): string;

    public function shippedStatusValue(): string;

    public function exceptionStatusValue(): string;

    public function statusLabel(string $statusValue): string;

    public function statusColor(string $statusValue): string;

    public function statusIcon(string $statusValue): string;

    public function isPendingStatus(string $statusValue): bool;

    public function isCancellableStatus(string $statusValue): bool;

    public function hasPackageUnitItems(string $shipmentId): bool;

    public function formattedEventLocation(?string $city, ?string $state, ?string $country): string;
}
