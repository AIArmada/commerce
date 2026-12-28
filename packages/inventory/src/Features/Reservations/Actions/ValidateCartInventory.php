<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Reservations\Actions;

use AIArmada\Cart\Cart;
use AIArmada\Cart\Events\ItemAdded;
use AIArmada\Cart\Exceptions\CartConflictException;
use AIArmada\Cart\Models\CartItem;
use AIArmada\Inventory\Exceptions\InsufficientInventoryException;
use AIArmada\Inventory\Features\Reservations\Persistence\InventoryAllocationService;
use AIArmada\Inventory\Features\Reservations\Queries\CartReservationIdentity;
use AIArmada\Inventory\Queries\InventoryDemandResolver;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Validates inventory availability when items are added to cart.
 *
 * Composite lines validate and allocate their actual component demand. Demand
 * is merged per inventory model across the whole cart, so a standalone line
 * and a component line for the same SKU never allocate twice.
 */
final readonly class ValidateCartInventory
{
    private const string SNAPSHOT_METADATA_KEY = 'inventory.item_snapshots';

    public function __construct(
        private InventoryAllocationService $allocationService,
    ) {}

    public function execute(ItemAdded $event): void
    {
        if (! config('inventory.cart.validate_on_add', false)) {
            return;
        }

        $item = $event->item;
        $cart = $event->cart;
        $cartId = CartReservationIdentity::fromCart($cart);
        $cartReference = CartReservationIdentity::referenceFromCart($cart);

        $items = [];

        foreach ($cart->getItems() as $cartItem) {
            $items[(string) $cartItem->id] = $cartItem;
        }

        $items[(string) $item->id] = $item;

        $demand = InventoryDemandResolver::forCart($items);

        if ($demand === []) {
            return;
        }

        $deficits = $this->deficits($demand, $cartId);

        if ($deficits === []) {
            $this->allocateIfConfigured($demand, $cartId, $cartReference);
            $this->markAllocated($cart, $demand);
            $this->rememberItemSnapshot($cart, $item);

            return;
        }

        if (! (bool) config('inventory.cart.allow_backorder', false)) {
            $deficit = $deficits[0];
            $this->restoreItem($cart, $item);

            throw new InsufficientInventoryException(
                sprintf(
                    'Insufficient inventory for %s. Requested: %d, Available: %d',
                    $deficit['name'],
                    $deficit['requested'],
                    $deficit['available']
                ),
                (string) $item->id,
                $deficit['requested'],
                $deficit['available']
            );
        }

        try {
            $this->assertBackorderLimit($deficits);
        } catch (InsufficientInventoryException $exception) {
            $this->restoreItem($cart, $item);

            throw $exception;
        }

        $this->markBackorder($cart, $deficits);

        $this->allocateIfConfigured($demand, $cartId, $cartReference, allowPartial: true);
        $this->rememberItemSnapshot($cart, $item);
    }

    public function rememberSnapshot(Cart $cart, CartItem $item): void
    {
        if (! config('inventory.cart.validate_on_add', false)) {
            return;
        }

        $this->rememberItemSnapshot($cart, $item);
    }

    public function forgetSnapshot(Cart $cart, CartItem $item): void
    {
        if (! config('inventory.cart.validate_on_add', false)) {
            return;
        }

        $cart->storage()->mutateMetadata(
            $cart->getIdentifier(),
            $cart->instance(),
            self::SNAPSHOT_METADATA_KEY,
            static function (mixed $current) use ($item): ?array {
                $snapshots = is_array($current) ? $current : [];
                unset($snapshots[(string) $item->id]);

                return $snapshots === [] ? null : $snapshots;
            }
        );
    }

    public function clearSnapshots(Cart $cart): void
    {
        if (! config('inventory.cart.validate_on_add', false)) {
            return;
        }

        $cart->storage()->mutateMetadata(
            $cart->getIdentifier(),
            $cart->instance(),
            self::SNAPSHOT_METADATA_KEY,
            static fn (): mixed => null
        );
    }

    /** @return array<string, mixed>|null */
    private function previousItemSnapshot(Cart $cart, CartItem $item): ?array
    {
        $snapshots = $cart->getMetadata(self::SNAPSHOT_METADATA_KEY);

        if (! is_array($snapshots)) {
            return null;
        }

        $snapshot = $snapshots[(string) $item->id] ?? null;

        return is_array($snapshot) ? $snapshot : null;
    }

    private function rememberItemSnapshot(Cart $cart, CartItem $item): void
    {
        $snapshot = $item->toArray();

        $cart->storage()->mutateMetadata(
            $cart->getIdentifier(),
            $cart->instance(),
            self::SNAPSHOT_METADATA_KEY,
            static function (mixed $current) use ($item, $snapshot): array {
                $snapshots = is_array($current) ? $current : [];
                $snapshots[(string) $item->id] = $snapshot;

                return $snapshots;
            }
        );
    }

    private function restoreItem(Cart $cart, CartItem $item): void
    {
        $snapshot = $this->previousItemSnapshot($cart, $item);

        if ($snapshot === null) {
            $cart->remove((string) $item->id);

            return;
        }

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $current = $cart->storageSnapshot();

            if ($current === null) {
                return;
            }

            $items = [];

            foreach ($current->items as $rawItem) {
                if (! is_array($rawItem) || ! isset($rawItem['id'])) {
                    continue;
                }

                $items[(string) $rawItem['id']] = $rawItem;
            }

            $items[(string) $item->id] = $snapshot;

            try {
                $cart->storage()->putItems(
                    $cart->getIdentifier(),
                    $cart->instance(),
                    $items,
                    $current->revision()
                );

                return;
            } catch (CartConflictException $exception) {
                if ($attempt === 2) {
                    throw $exception;
                }
            }
        }
    }

    /**
     * @param  array<string, array{
     *     model: Model,
     *     quantity: int,
     *     sources: array<string, array{name: string, quantity: int}>
     * }>  $demand
     * @return list<array{name: string, requested: int, available: int, backorder: int, sources: array<string, array{name: string, quantity: int}>}>
     */
    private function deficits(array $demand, string $cartId): array
    {
        $deficits = [];

        foreach ($demand as $entry) {
            $available = $this->allocationService->effectiveAvailable($entry['model'], $cartId);

            if ($available >= $entry['quantity']) {
                continue;
            }

            $deficits[] = [
                'name' => $this->sourceName($entry['sources']),
                'requested' => $entry['quantity'],
                'available' => $available,
                'backorder' => $entry['quantity'] - $available,
                'sources' => $entry['sources'],
            ];
        }

        return $deficits;
    }

    /**
     * @param  list<array{name: string, requested: int, available: int, backorder: int, sources: array<string, array{name: string, quantity: int}>}>  $deficits
     */
    private function assertBackorderLimit(array $deficits): void
    {
        $maxBackorder = config('inventory.cart.max_backorder_quantity');

        if ($maxBackorder === null) {
            return;
        }

        foreach ($deficits as $deficit) {
            if ($deficit['backorder'] <= (int) $maxBackorder) {
                continue;
            }

            throw new InsufficientInventoryException(
                sprintf(
                    'Backorder limit exceeded for %s. Max backorder: %d, Requested backorder: %d',
                    $deficit['name'],
                    (int) $maxBackorder,
                    $deficit['backorder']
                ),
                (string) array_key_first($deficit['sources']),
                $deficit['requested'],
                $deficit['available']
            );
        }
    }

    /**
     * @param  array<string, array{
     *     model: Model,
     *     quantity: int,
     *     sources: array<string, array{name: string, quantity: int}>
     * }>  $demand
     */
    private function allocateIfConfigured(array $demand, string $cartId, string $cartReference, bool $allowPartial = false): void
    {
        if (! (bool) config('inventory.cart.auto_allocate_on_add', false)) {
            return;
        }

        $ttl = (int) config('inventory.allocation_ttl_minutes', 30);

        DB::transaction(function () use ($demand, $cartId, $cartReference, $ttl, $allowPartial): void {
            foreach ($demand as $entry) {
                $quantity = $allowPartial
                    ? min($entry['quantity'], $this->allocationService->effectiveAvailable($entry['model'], $cartId))
                    : $entry['quantity'];

                if ($quantity <= 0) {
                    continue;
                }

                $this->allocationService->allocate(
                    $entry['model'],
                    $quantity,
                    $cartId,
                    $ttl,
                    cartReference: $cartReference,
                );
            }
        });
    }

    /**
     * @param  array<string, array{
     *     model: Model,
     *     quantity: int,
     *     sources: array<string, array{name: string, quantity: int}>
     * }>  $demand
     */
    private function markAllocated(Cart $cart, array $demand): void
    {
        if (! (bool) config('inventory.cart.auto_allocate_on_add', false)) {
            return;
        }

        $metadataKey = config('inventory.cart.allocation_metadata_key', 'inventory_allocated');

        foreach ($demand as $entry) {
            foreach ($entry['sources'] as $itemId => $source) {
                $cart->setMetadata($metadataKey . '.' . $itemId, [
                    'allocated' => true,
                    'quantity' => $source['quantity'],
                    'allocated_at' => CarbonImmutable::now()->toISOString(),
                ]);
            }
        }
    }

    /**
     * @param  list<array{name: string, requested: int, available: int, backorder: int, sources: array<string, array{name: string, quantity: int}>}>  $deficits
     */
    private function markBackorder(Cart $cart, array $deficits): void
    {
        $metadataKey = config('inventory.cart.backorder_metadata_key', 'is_backorder');

        foreach ($deficits as $deficit) {
            foreach ($deficit['sources'] as $itemId => $source) {
                $cart->setMetadata($metadataKey . '.' . $itemId, [
                    'is_backorder' => true,
                    'available_quantity' => $deficit['available'],
                    'backorder_quantity' => $deficit['backorder'],
                    'marked_at' => CarbonImmutable::now()->toISOString(),
                ]);
            }
        }
    }

    /**
     * @param  array<string, array{name: string, quantity: int}>  $sources
     */
    private function sourceName(array $sources): string
    {
        $first = reset($sources);

        return $first === false ? 'cart item' : $first['name'];
    }
}
