<?php

declare(strict_types=1);

namespace AIArmada\Events\Integrations\Inventory;

use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\Events\Contracts\TicketStockPort;
use AIArmada\Inventory\Features\Stock\Api\StockApi;
use AIArmada\Ticketing\Features\TicketTypes\Api\TicketTypeApi;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Log;
use RuntimeException;

final class InventoryTicketStockPort implements TicketStockPort
{
    public function __construct(
        private readonly Application $app,
    ) {}

    public function syncQuota(string $ticketTypeId, int $quantity): void
    {
        $this->stockApi()->syncDefaultInventoryQuantity(
            $this->ticketTypeMorphClass($ticketTypeId),
            $ticketTypeId,
            $quantity,
        );
    }

    public function ship(string $ticketTypeId, int $quantity, string $reason, ?string $reference = null): void
    {
        $this->stockApi()->shipFromDefaultInventory(
            $this->ticketTypeMorphClass($ticketTypeId),
            $ticketTypeId,
            $quantity,
            $reason,
            $reference,
        );
    }

    public function restoreRefundedRegistrationItemInventory(
        string $orderId,
        ?string $orderNumber,
        string $registrationItemId,
        string $ticketTypeId,
        int $quantity,
    ): void {
        $stockApi = $this->stockApi();
        $morphType = $this->ticketTypeMorphClass($ticketTypeId);

        $reason = 'event_registration_item_refunded:' . $registrationItemId;
        $note = sprintf('Restored from refunded event registration item %s', $registrationItemId);

        $restored = $stockApi->restoredInventoryQuantity($morphType, $ticketTypeId, $reason);

        $remaining = max(0, $quantity - $restored);

        if ($remaining === 0) {
            return;
        }

        $restoredByLocation = $stockApi->restoredInventoryQuantitiesByLocation($morphType, $ticketTypeId, $reason);

        $references = array_values(array_filter(
            [$orderId, $orderNumber],
            static fn (?string $value): bool => $value !== null && $value !== '',
        ));

        $shipments = $stockApi->inventoryShipmentsForReferences($morphType, $ticketTypeId, $references);

        foreach ($shipments as $shipment) {
            if ($remaining === 0 || $shipment->fromLocationId === null) {
                continue;
            }

            $locationId = $shipment->fromLocationId;
            $alreadyRestored = $restoredByLocation[$locationId] ?? 0;
            $restorable = min($remaining, max(0, $shipment->quantity - $alreadyRestored));

            if ($restorable < 1) {
                continue;
            }

            $stockApi->receiveStock(
                $morphType,
                $ticketTypeId,
                $locationId,
                $restorable,
                $reason,
                $note,
                null,
                null,
            );

            $restoredByLocation[$locationId] = $alreadyRestored + $restorable;
            $remaining -= $restorable;
        }

        if ($remaining > 0) {
            Log::warning('Could not restore all ticket inventory for the refunded registration item.', [
                'order_id' => $orderId,
                'ticket_type_id' => $ticketTypeId,
                'quantity_remaining' => $remaining,
                'registration_item_id' => $registrationItemId,
            ]);
        }
    }

    private function stockApi(): StockApi
    {
        if (! interface_exists(StockApi::class) || ! $this->app->bound(StockApi::class)) {
            throw new RuntimeException('The AIArmada inventory integration is unavailable.');
        }

        return $this->app->make(StockApi::class);
    }

    private function ticketTypeMorphClass(string $ticketTypeId): string
    {
        if (! interface_exists(TicketTypeApi::class) || ! $this->app->bound(TicketTypeApi::class)) {
            throw new RuntimeException('The AIArmada inventory integration is unavailable.');
        }

        $ticketTypeClass = ModelClassGuard::assertModelClass(
            $this->app->make(TicketTypeApi::class)->ticketTypeModelClass(),
        );
        $ticketType = $ticketTypeClass::query()->findOrFail($ticketTypeId);

        return $ticketType->getMorphClass();
    }
}
