<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Reservations\Queries;

use AIArmada\Cart\Cart;
use AIArmada\Cart\Models\CartItem;
use AIArmada\Inventory\Features\Reservations\Api\CartStockValidation;
use AIArmada\Inventory\Features\Reservations\Persistence\InventoryAllocationService;
use AIArmada\Inventory\Queries\InventoryDemandResolver;

final readonly class CartStockValidationQuery implements CartStockValidation
{
    public function __construct(private InventoryAllocationService $allocationService) {}

    public function validate(Cart $cart, ?CartItem $include = null): array
    {
        $issues = [];
        $allAvailable = true;
        $cartIdentifier = CartReservationIdentity::fromCart($cart);

        $items = [];

        foreach ($cart->getItems() as $item) {
            $items[(string) $item->id] = $item;
        }

        if ($include !== null) {
            $items[(string) $include->id] = $include;
        }

        foreach (InventoryDemandResolver::forCart($items) as $entry) {
            $model = $entry['model'];
            $effectiveAvailable = $this->allocationService->effectiveAvailable($model, $cartIdentifier);

            if ($effectiveAvailable >= $entry['quantity']) {
                continue;
            }

            $allAvailable = false;

            $ownAllocations = $this->allocationService->getAllocations($model, $cartIdentifier);
            $locationBreakdown = [];
            foreach ($ownAllocations as $allocation) {
                $locationBreakdown[] = [
                    'location_id' => $allocation->location_id,
                    'location_name' => $allocation->location->name ?? 'Unknown',
                    'quantity' => $allocation->quantity,
                ];
            }

            foreach ($entry['sources'] as $itemId => $source) {
                $previous = $issues[$itemId] ?? null;

                if ($previous !== null && $previous['requested'] - $previous['available'] >= $entry['quantity'] - $effectiveAvailable) {
                    continue;
                }

                $issues[$itemId] = [
                    'name' => $source['name'],
                    'requested' => $entry['quantity'],
                    'available' => $effectiveAvailable,
                    'allocations' => $locationBreakdown,
                ];
            }
        }

        return [
            'available' => $allAvailable,
            'issues' => $issues,
        ];
    }
}
