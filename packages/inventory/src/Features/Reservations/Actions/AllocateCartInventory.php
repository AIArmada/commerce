<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Reservations\Actions;

use AIArmada\Cart\Cart;
use AIArmada\Inventory\Features\Reservations\Api\CartStockAllocation;
use AIArmada\Inventory\Features\Reservations\Models\InventoryAllocation;
use AIArmada\Inventory\Features\Reservations\Persistence\InventoryAllocationService;
use AIArmada\Inventory\Features\Reservations\Queries\CartReservationIdentity;
use AIArmada\Inventory\Queries\InventoryDemandResolver;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final readonly class AllocateCartInventory implements CartStockAllocation
{
    public function __construct(private InventoryAllocationService $allocationService) {}

    public function reserve(Cart $cart, int $ttlMinutes): void
    {
        $this->execute($cart, $ttlMinutes);
    }

    /** @return array<string, Collection<int, InventoryAllocation>> */
    public function execute(Cart $cart, int $ttlMinutes = 30): array
    {
        if ($ttlMinutes <= 0) {
            throw new InvalidArgumentException('TTL minutes must be positive');
        }

        return DB::transaction(function () use ($cart, $ttlMinutes): array {
            $results = [];
            $cartIdentifier = CartReservationIdentity::fromCart($cart);
            $cartReference = CartReservationIdentity::referenceFromCart($cart);
            $demand = InventoryDemandResolver::forCart($cart->getItems());

            $this->allocationService->releaseAllForCart($cartIdentifier);

            foreach ($demand as $entry) {
                $allocations = $this->allocationService->allocate(
                    $entry['model'],
                    $entry['quantity'],
                    $cartIdentifier,
                    $ttlMinutes,
                    cartReference: $cartReference,
                );

                foreach (array_keys($entry['sources']) as $itemId) {
                    $existing = $results[$itemId] ?? new Collection;
                    $results[$itemId] = $existing->merge($allocations);
                }
            }

            return $results;
        });
    }
}
