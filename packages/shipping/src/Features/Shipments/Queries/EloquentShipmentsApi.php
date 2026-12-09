<?php

declare(strict_types=1);

namespace AIArmada\Shipping\Features\Shipments\Queries;

use AIArmada\Shipping\Features\Shipments\Api\ShipmentsApi;
use AIArmada\Shipping\Features\Shipments\Models\Shipment;
use AIArmada\Shipping\Features\Shipments\States\ExceptionStatus;
use AIArmada\Shipping\Features\Shipments\States\Pending;
use AIArmada\Shipping\Features\Shipments\States\ShipmentStatus;
use AIArmada\Shipping\Features\Shipments\States\Shipped;
use AIArmada\Shipping\ShippingManager;

final readonly class EloquentShipmentsApi implements ShipmentsApi
{
    public function __construct(
        private ShippingManager $shippingManager,
    ) {}

    public function shipmentModelClass(): string
    {
        return Shipment::class;
    }

    public function carrierOptions(): array
    {
        return collect($this->shippingManager->getAvailableDrivers())
            ->mapWithKeys(fn (string $driver): array => [$driver => ucfirst($driver)])
            ->toArray();
    }

    public function statusOptions(): array
    {
        return ShipmentStatus::options();
    }

    public function pendingStatusValue(): string
    {
        return ShipmentStatus::normalize(Pending::class);
    }

    public function shippedStatusValue(): string
    {
        return ShipmentStatus::normalize(Shipped::class);
    }

    public function exceptionStatusValue(): string
    {
        return ShipmentStatus::normalize(ExceptionStatus::class);
    }

    public function statusLabel(string $statusValue): string
    {
        return $this->stateFor($statusValue)?->label() ?? $statusValue;
    }

    public function statusColor(string $statusValue): string
    {
        return $this->stateFor($statusValue)?->color() ?? 'gray';
    }

    public function statusIcon(string $statusValue): string
    {
        return $this->stateFor($statusValue)?->icon() ?? 'heroicon-o-question-mark-circle';
    }

    public function isPendingStatus(string $statusValue): bool
    {
        return $this->stateFor($statusValue)?->isPending() ?? false;
    }

    public function isCancellableStatus(string $statusValue): bool
    {
        return $this->stateFor($statusValue)?->isCancellable() ?? false;
    }

    public function hasPackageUnitItems(string $shipmentId): bool
    {
        return Shipment::query()
            ->whereKey($shipmentId)
            ->whereHas('items', fn ($query) => $query->whereNotNull('package_unit_ordinal'))
            ->exists();
    }

    public function formattedEventLocation(?string $city, ?string $state, ?string $country): string
    {
        return collect([$city, $state, $country])
            ->filter()
            ->implode(', ');
    }

    private function stateFor(string $statusValue): ?ShipmentStatus
    {
        if ($statusValue === '') {
            return null;
        }

        $state = ShipmentStatus::fromString($statusValue, new Shipment);

        return $state->getValue() === $statusValue ? $state : null;
    }
}
