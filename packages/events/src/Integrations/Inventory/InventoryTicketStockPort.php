<?php

declare(strict_types=1);

namespace AIArmada\Events\Integrations\Inventory;

use AIArmada\Events\Contracts\TicketStockPort;
use AIArmada\Inventory\Enums\MovementType;
use AIArmada\Inventory\Features\Stock\Actions\SetDefaultInventoryQuantity;
use AIArmada\Inventory\Features\Stock\Models\InventoryMovement;
use AIArmada\Inventory\Features\Stock\Services\InventoryService;
use AIArmada\Ticketing\Features\TicketTypes\Models\TicketType;
use Illuminate\Support\Facades\Log;
use RuntimeException;

final class InventoryTicketStockPort implements TicketStockPort
{
    public function syncQuota(string $ticketTypeId, int $quantity): void
    {
        $this->ensureAvailable();

        $ticketType = TicketType::query()->findOrFail($ticketTypeId);
        app(SetDefaultInventoryQuantity::class)->execute($ticketType, $quantity);
    }

    public function ship(string $ticketTypeId, int $quantity, string $reason, ?string $reference = null): void
    {
        $this->ensureAvailable();

        $ticketType = TicketType::query()->findOrFail($ticketTypeId);

        app(InventoryService::class)->shipFromDefault($ticketType, $quantity, $reason, $reference);
    }

    public function restoreRefundedRegistrationItemInventory(
        string $orderId,
        ?string $orderNumber,
        string $registrationItemId,
        string $ticketTypeId,
        int $quantity,
    ): void {
        $this->ensureAvailable();

        $reason = 'event_registration_item_refunded:' . $registrationItemId;
        $note = sprintf('Restored from refunded event registration item %s', $registrationItemId);

        $ticketType = TicketType::query()->findOrFail($ticketTypeId);
        $morphType = $ticketType->getMorphClass();

        $restored = (int) InventoryMovement::query()
            ->where('type', MovementType::Receipt->value)
            ->where('reason', $reason)
            ->where('inventoryable_type', $morphType)
            ->where('inventoryable_id', $ticketType->getKey())
            ->sum('quantity');

        $remaining = max(0, $quantity - $restored);

        if ($remaining === 0) {
            return;
        }

        $restoredByLocation = InventoryMovement::query()
            ->where('type', MovementType::Receipt->value)
            ->where('reason', $reason)
            ->where('inventoryable_type', $morphType)
            ->where('inventoryable_id', $ticketType->getKey())
            ->whereNotNull('to_location_id')
            ->selectRaw('to_location_id, SUM(quantity) as restored_quantity')
            ->groupBy('to_location_id')
            ->pluck('restored_quantity', 'to_location_id')
            ->all();

        $references = array_values(array_filter(
            [$orderId, $orderNumber],
            static fn (?string $value): bool => $value !== null && $value !== '',
        ));

        $shipments = InventoryMovement::query()
            ->where('type', MovementType::Shipment->value)
            ->whereIn('reference', $references)
            ->where('inventoryable_type', $morphType)
            ->where('inventoryable_id', $ticketType->getKey())
            ->orderBy('created_at')
            ->get();

        foreach ($shipments as $shipment) {
            if ($remaining === 0 || ! $shipment instanceof InventoryMovement || $shipment->from_location_id === null) {
                continue;
            }

            $locationId = (string) $shipment->from_location_id;
            $alreadyRestored = (int) ($restoredByLocation[$locationId] ?? 0);
            $restorable = min($remaining, max(0, (int) $shipment->quantity - $alreadyRestored));

            if ($restorable < 1) {
                continue;
            }

            app(InventoryService::class)->receive(
                model: $ticketType,
                locationId: $locationId,
                quantity: $restorable,
                reason: $reason,
                note: $note,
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

    private function ensureAvailable(): void
    {
        if (! class_exists(TicketType::class) || ! class_exists(InventoryMovement::class)) {
            throw new RuntimeException('The AIArmada inventory integration is unavailable.');
        }
    }
}
