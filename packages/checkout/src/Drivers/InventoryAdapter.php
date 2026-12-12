<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Drivers;

use AIArmada\Checkout\Contracts\CheckoutInventory;
use AIArmada\Inventory\Contracts\CheckoutReservationServiceInterface;
use AIArmada\Inventory\Data\ReservationLine;
use AIArmada\Inventory\Data\ReservationOutcome;
use LogicException;

final class InventoryAdapter implements CheckoutInventory
{
    /** @param list<ReservationLine> $lines */
    public function reserve(string $reference, array $lines, int $ttl = 900): ReservationOutcome
    {
        return $this->getService()->reserve($reference, $lines, $ttl);
    }

    public function release(string $reference): ReservationOutcome
    {
        return $this->getService()->release($reference);
    }

    public function commit(string $reference, string $orderId): ReservationOutcome
    {
        return $this->getService()->commit($reference, $orderId);
    }

    public function extend(string $reference, int $ttl): ReservationOutcome
    {
        return $this->getService()->extend($reference, $ttl);
    }

    public function find(string $reference): ReservationOutcome
    {
        return $this->getService()->find($reference);
    }

    public function isInventoryPackageInstalled(): bool
    {
        return \interface_exists(CheckoutReservationServiceInterface::class);
    }

    private function getService(): CheckoutReservationServiceInterface
    {
        if (! $this->isInventoryPackageInstalled() || ! app()->bound(CheckoutReservationServiceInterface::class)) {
            throw new LogicException('Install and enable aiarmada/inventory to manage inventory reservations.');
        }

        return app(CheckoutReservationServiceInterface::class);
    }
}
