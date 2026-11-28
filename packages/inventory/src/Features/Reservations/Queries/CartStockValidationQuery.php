<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Reservations\Queries;

use AIArmada\Cart\Cart;
use AIArmada\Inventory\Features\Reservations\Api\CartStockValidation;
use AIArmada\Inventory\Features\Reservations\Persistence\InventoryAllocationService;
use AIArmada\Inventory\Queries\InventoryDemandResolver;

final readonly class CartStockValidationQuery implements CartStockValidation
{
    public function __construct(private InventoryAllocationService $allocationService) {}

    public function validate(Cart $cart): array
    {
        $issues = [];
        $allAvailable = true;
        $cartIdentifier = CartReservationIdentity::fromCart($cart);

        foreach (InventoryDemandResolver::forCart($cart->getItems()) as $entry) {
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
