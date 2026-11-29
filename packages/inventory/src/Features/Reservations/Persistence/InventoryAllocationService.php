<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Reservations\Persistence;

use AIArmada\CommerceSupport\Support\OwnerBatchRunner;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Inventory\Contracts\BatchReservationBalances;
use AIArmada\Inventory\Data\AllocationStrategy;
use AIArmada\Inventory\Exceptions\InsufficientInventoryException;
use AIArmada\Inventory\Features\Reservations\Api\CartStockReservations;
use AIArmada\Inventory\Features\Reservations\Events\InventoryAllocated;
use AIArmada\Inventory\Features\Reservations\Events\InventoryReleased;
use AIArmada\Inventory\Features\Reservations\Models\InventoryAllocation;
use AIArmada\Inventory\Features\Reservations\Models\InventoryReservation;
use AIArmada\Inventory\Features\Stock\Api\AllocationCandidates;
use AIArmada\Inventory\Features\Stock\Api\CommittedStockMovement;
use AIArmada\Inventory\Features\Stock\Api\ReservationStock;
use AIArmada\Inventory\Features\Stock\Api\StockAvailability;
use AIArmada\Inventory\Support\InventoryOwnerScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use InvalidArgumentException;
use RuntimeException;

/**
 * Manages inventory allocations (reservations) for shopping carts.
 *
 * Allocations temporarily reserve stock while customers shop, preventing
 * overselling. Allocations have a TTL and are automatically released if
 * not committed (converted to actual shipments) within that time.
 *
 * @example Allocate stock for a cart
 * ```php
 * $service = app(InventoryAllocationService::class);
 * $allocations = $service->allocate($product, 5, $cartId, ttlMinutes: 30);
 * ```
 * @example Release allocations when cart is abandoned
 * ```php
 * $service->releaseAllForCart($cartId);
 * ```
 * @example Commit allocations after payment
 * ```php
 * $movements = $service->commitForCart($cartId, $orderId);
 * ```
 * @example Check available stock (considers allocations)
 * ```php
 * $available = $service->getTotalAvailable($product);
 * ```
 */
final class InventoryAllocationService implements CartStockReservations
{
    public function __construct(
        private StockAvailability $availability,
        private ReservationStock $stock,
        private AllocationCandidates $candidates,
    ) {}

    /**
     * Allocate inventory for a cart.
     *
     * Reserves stock across one or more locations based on the configured
     * allocation strategy. If insufficient stock is available, throws an
     * exception unless backorders are enabled.
     *
     * @param  Model  $model  The inventoryable model (e.g., Product)
     * @param  int  $quantity  Quantity to allocate
     * @param  string  $cartId  Cart identifier for this allocation
     * @param  int  $ttlMinutes  How long the allocation remains valid
     * @return Collection<int, InventoryAllocation> Created allocation records
     *
     * @throws InvalidArgumentException If quantity or TTL is not positive
     * @throws InsufficientInventoryException If insufficient stock available
     */
    public function allocate(
        Model $model,
        int $quantity,
        string $cartId,
        int $ttlMinutes = 30,
        ?string $reservationGroupId = null,
    ): Collection {
        if ($quantity <= 0) {
            throw new InvalidArgumentException('Quantity must be positive');
        }

        if ($ttlMinutes <= 0) {
            throw new InvalidArgumentException('TTL minutes must be positive');
        }

        if (mb_trim($cartId) === '') {
            throw new InvalidArgumentException('Allocation reference must not be empty');
        }

        return DB::transaction(function () use ($model, $quantity, $cartId, $ttlMinutes, $reservationGroupId): Collection {
            if ($reservationGroupId === null) {
                $this->release($model, $cartId);
            } else {
                $groupQuery = InventoryReservation::query()
                    ->whereKey($reservationGroupId)
                    ->where('reference', $cartId)
                    ->where('status', InventoryReservation::STATE_RESERVED);

                if (InventoryOwnerScope::isEnabled()) {
                    $owner = InventoryOwnerScope::resolveOwner();
                    OwnerContext::assertResolvedOrExplicitGlobal($owner);
                    $groupQuery->forOwner($owner, false);
                }

                $groupQuery->lockForUpdate()->firstOrFail();
            }

            $strategy = $this->getStrategy($model);
            $allowSplit = $strategy->allowsSplit() && config('inventory.allow_split_allocation', true);

            $levels = $this->candidates->locked($model->getMorphClass(), (string) $model->getKey(), $strategy);
            /** @var Collection<int, InventoryAllocation> $allocations */
            $allocations = new Collection;
            $remaining = $quantity;
            $expiresAt = CarbonImmutable::now()->addMinutes($ttlMinutes);

            foreach ($levels as $level) {
                if ($remaining <= 0) {
                    break;
                }

                $available = $level['available'];

                if ($available <= 0) {
                    continue;
                }

                $toAllocate = $allowSplit ? min($remaining, $available) : ($available >= $remaining ? $remaining : 0);

                if ($toAllocate <= 0) {
                    continue;
                }

                // Create allocation record
                $allocation = InventoryAllocation::create([
                    'inventoryable_type' => $model->getMorphClass(),
                    'inventoryable_id' => $model->getKey(),
                    'location_id' => $level['location_id'],
                    'level_id' => $level['id'],
                    'cart_id' => $cartId,
                    'reservation_group_id' => $reservationGroupId,
                    'quantity' => $toAllocate,
                    'expires_at' => $expiresAt,
                ]);

                // Update reserved quantity
                if (! $allocation->exists) {
                    throw new RuntimeException('Inventory allocation creation was cancelled.');
                }

                $this->stock->reserve($level['id'], $toAllocate);

                $allocations->push($allocation);
                $remaining -= $toAllocate;

                // For single location strategy, break after first allocation
                if (! $allowSplit) {
                    break;
                }
            }

            if ($remaining > 0) {
                // The enclosing transaction rolls back every allocation and stock update.
                $allocatedQuantity = $quantity - $remaining;

                throw new InsufficientInventoryException(
                    sprintf('Insufficient inventory. Requested: %d, Available: %d', $quantity, $allocatedQuantity),
                    (string) $model->getKey(),
                    $quantity,
                    $allocatedQuantity
                );
            }

            if ($allocations->isNotEmpty()) {
                Event::dispatch(new InventoryAllocated($model, $allocations, $cartId));
            }

            return $allocations;
        }, 3);
    }

    /**
     * Release a single allocation directly.
     *
     * @param  InventoryAllocation  $allocation  The allocation to release
     * @return int Released quantity (0 if allocation not found or already released)
     */
    public function releaseAllocation(InventoryAllocation $allocation): int
    {
        return DB::transaction(function () use ($allocation): int {
            $allocationQuery = InventoryOwnerScope::forMutation(
                InventoryAllocation::query()
                    ->whereKey($allocation->getKey())
                    ->whereNull('reservation_group_id')
                    ->lockForUpdate()
                    ->with('location')
            );

            $lockedAllocation = $allocationQuery->first();

            if ($lockedAllocation === null) {
                return 0;
            }

            // Ensure relationships are loaded
            $lockedAllocation->loadMissing('inventoryable');

            $quantity = $lockedAllocation->quantity;
            $this->releaseBalance($lockedAllocation);

            $inventoryable = $lockedAllocation->inventoryable;
            $cartId = $lockedAllocation->cart_id;

            if (! $lockedAllocation->delete()) {
                throw new RuntimeException('Inventory allocation deletion was cancelled.');
            }

            if ($inventoryable !== null) {
                Event::dispatch(new InventoryReleased($inventoryable, $quantity, $cartId));
            }

            return $quantity;
        }, 3);
    }

    /**
     * Release allocations for a model/cart.
     *
     * Releases all allocations matching the model and cart ID combination.
     * Use this when a customer removes an item from their cart.
     *
     * @param  Model  $model  The inventoryable model
     * @param  string  $cartId  Cart identifier
     * @return int Total quantity released
     */
    public function release(Model $model, string $cartId): int
    {
        return DB::transaction(function () use ($model, $cartId): int {
            $allocationsQuery = InventoryOwnerScope::forMutation(
                InventoryAllocation::query()
                    ->where('inventoryable_type', $model->getMorphClass())
                    ->where('inventoryable_id', $model->getKey())
                    ->forCart($cartId)->whereNull('reservation_group_id')
                    ->with('location')
                    ->orderBy('id')
                    ->lockForUpdate()
            );

            $allocations = $allocationsQuery->get();

            $totalReleased = 0;

            foreach ($allocations as $allocation) {
                $this->releaseBalance($allocation);
                $totalReleased += $allocation->quantity;
                if (! $allocation->delete()) {
                    throw new RuntimeException('Inventory allocation deletion was cancelled.');
                }
            }

            if ($totalReleased > 0) {
                Event::dispatch(new InventoryReleased($model, $totalReleased, $cartId));
            }

            return $totalReleased;
        }, 3);
    }

    /**
     * Release all allocations for a cart (across all products).
     *
     * Use this when a cart is abandoned, cleared, or cancelled.
     * Releases reserved stock back to available inventory.
     *
     * @param  string  $cartId  Cart identifier
     * @return int Total quantity released across all products
     */
    public function releaseAllForCart(string $cartId): int
    {
        return DB::transaction(function () use ($cartId): int {
            $allocationsQuery = InventoryOwnerScope::forMutation(
                InventoryAllocation::query()
                    ->forCart($cartId)->whereNull('reservation_group_id')
                    ->with('location')
                    ->orderBy('id')
                    ->lockForUpdate()
            );

            $allocations = $allocationsQuery->get();

            $totalReleased = 0;

            foreach ($allocations as $allocation) {
                $this->releaseBalance($allocation);
                $totalReleased += $allocation->quantity;
                if (! $allocation->delete()) {
                    throw new RuntimeException('Inventory allocation deletion was cancelled.');
                }
            }

            return $totalReleased;
        }, 3);
    }

    /**
     * Release only the allocations owned by one checkout reservation group.
     */
    public function releaseAllForReservationGroup(string $reservationGroupId): int
    {
        return DB::transaction(function () use ($reservationGroupId): int {
            $allocationsQuery = InventoryOwnerScope::forMutation(
                InventoryAllocation::query()
                    ->where('reservation_group_id', $reservationGroupId)
                    ->orderBy('id')
                    ->lockForUpdate()
            );

            $allocations = $allocationsQuery->get();
            $totalReleased = 0;

            foreach ($allocations as $allocation) {
                $this->releaseBalance($allocation);
                $totalReleased += $allocation->quantity;
                if (! $allocation->delete()) {
                    throw new RuntimeException('Inventory allocation deletion was cancelled.');
                }
            }

            return $totalReleased;
        }, 3);
    }

    /**
     * Commit allocations (convert to shipments after payment).
     *
     * Call this after a successful payment to convert reserved stock into
     * actual shipments. Creates inventory movements and updates stock levels.
     *
     * @param  string  $cartId  Cart identifier with allocations to commit
     * @param  string|null  $orderId  Optional order ID for movement reference
     * @return list<CommittedStockMovement> Created shipment movements
     */
    public function commit(string $cartId, ?string $orderId = null): array
    {
        return DB::transaction(function () use ($cartId, $orderId): array {
            $allocationsQuery = InventoryOwnerScope::forMutation(
                InventoryAllocation::query()
                    ->forCart($cartId)->whereNull('reservation_group_id')
                    ->with('location')
                    ->orderBy('id')
                    ->lockForUpdate()
            );

            $allocations = $allocationsQuery->get();

            $movements = [];

            foreach ($allocations as $allocation) {
                $this->commitBatchBalance($allocation);
                $movements[] = $this->stock->commit(
                    $allocation->level_id,
                    $allocation->quantity,
                    $orderId,
                    sprintf('Committed from cart %s', $cartId),
                    $allocation->batch_id,
                );
                if (! $allocation->delete()) {
                    throw new RuntimeException('Inventory allocation deletion was cancelled.');
                }
            }

            return $movements;
        }, 3);
    }

    /**
     * Commit only the allocations owned by one checkout reservation group.
     *
     * @return list<CommittedStockMovement>
     */
    public function commitReservationGroup(string $reservationGroupId, string $reference, ?string $orderId = null): array
    {
        return DB::transaction(function () use ($reservationGroupId, $reference, $orderId): array {
            $allocationsQuery = InventoryOwnerScope::forMutation(
                InventoryAllocation::query()
                    ->where('reservation_group_id', $reservationGroupId)
                    ->orderBy('id')
                    ->lockForUpdate()
            );

            $allocations = $allocationsQuery->get();
            $movements = [];

            foreach ($allocations as $allocation) {
                $this->commitBatchBalance($allocation);
                $movements[] = $this->stock->commit(
                    $allocation->level_id,
                    $allocation->quantity,
                    $orderId,
                    sprintf('Committed from checkout reference %s', $reference),
                    $allocation->batch_id,
                );
                if (! $allocation->delete()) {
                    throw new RuntimeException('Inventory allocation deletion was cancelled.');
                }
            }

            return $movements;
        }, 3);
    }

    /**
     * Extend allocations for a cart.
     *
     * Pushes the expiration time forward. Call this when a customer
     * shows activity (page views, cart updates) to prevent early expiration.
     *
     * @param  string  $cartId  Cart identifier
     * @param  int  $minutes  Additional minutes to extend
     * @return int Number of allocations extended
     */
    public function extendAllocations(string $cartId, int $minutes): int
    {
        if ($minutes <= 0) {
            throw new InvalidArgumentException('TTL minutes must be positive');
        }

        $newExpiry = CarbonImmutable::now()->addMinutes($minutes);

        $query = InventoryOwnerScope::forMutation(
            InventoryAllocation::query()->forCart($cartId)->whereNull('reservation_group_id')->with('location')
        );

        return $query->update(['expires_at' => $newExpiry]);
    }

    public function extendReservationGroupAllocations(string $reservationGroupId, int $minutes): int
    {
        if ($minutes <= 0) {
            throw new InvalidArgumentException('TTL minutes must be positive');
        }

        return InventoryOwnerScope::forMutation(
            InventoryAllocation::query()
                ->where('reservation_group_id', $reservationGroupId)
                ->with('location')
        )->update(['expires_at' => CarbonImmutable::now()->addMinutes($minutes)]);
    }

    /**
     * Get allocations for a cart.
     *
     * @return Collection<int, InventoryAllocation>
     */
    public function getAllocationsForCart(string $cartId): Collection
    {
        $query = InventoryOwnerScope::forMutation(
            InventoryAllocation::query()
                ->forCart($cartId)->whereNull('reservation_group_id')
                ->active()
                ->with(['location', 'level', 'inventoryable'])
        );

        return $query->get();
    }

    /**
     * Get allocation for a specific model/cart.
     *
     * @return Collection<int, InventoryAllocation>
     */
    public function getAllocations(Model $model, string $cartId): Collection
    {
        $query = InventoryOwnerScope::forMutation(
            InventoryAllocation::query()
                ->where('inventoryable_type', $model->getMorphClass())
                ->where('inventoryable_id', $model->getKey())
                ->forCart($cartId)->whereNull('reservation_group_id')
                ->active()
                ->with('location')
        );

        return $query->get();
    }

    /**
     * Check if a model has sufficient available inventory.
     */
    public function hasAvailableInventory(Model $model, int $quantity): bool
    {
        return $quantity > 0 && $this->effectiveAvailable($model) >= $quantity;
    }

    /**
     * Get total available for a model (convenience method).
     */
    public function getTotalAvailable(Model $model): int
    {
        $total = 0;

        foreach ($this->availability->forAllocation([['type' => $model->getMorphClass(), 'id' => (string) $model->getKey()]]) as $row) {
            $total += $row['available'];
        }

        return $total;
    }

    public function effectiveAvailable(Model $model, ?string $cartId = null): int
    {
        $held = [];

        if ($cartId !== null) {
            foreach ($this->getAllocations($model, $cartId) as $allocation) {
                $held[$allocation->location_id] = ($held[$allocation->location_id] ?? 0) + $allocation->quantity;
            }
        }

        $total = 0;
        $allowsSplit = $this->allowsSplit($model);

        foreach ($this->availability->forAllocation([['type' => $model->getMorphClass(), 'id' => (string) $model->getKey()]]) as $row) {
            $available = $row['available'] + ($held[$row['location_id']] ?? 0);
            $total = $allowsSplit ? $total + $available : max($total, $available);
        }

        return $total;
    }

    private function allowsSplit(Model $model): bool
    {
        return $this->getStrategy($model)->allowsSplit() && (bool) config('inventory.allow_split_allocation', true);
    }

    /**
     * Validate availability for multiple items.
     *
     * Checks if all items can be fulfilled. Use this before attempting
     * allocation to provide user-friendly messaging about unavailable items.
     *
     * @param  array<array{model: Model, quantity: int}>  $items  Items to validate
     * @return array{available: bool, issues: array<array{model: Model, requested: int, available: int}>}
     *
     * @example
     * ```php
     * $result = $service->validateAvailability([
     *     ['model' => $productA, 'quantity' => 2],
     *     ['model' => $productB, 'quantity' => 5],
     * ]);
     *
     * if (!$result['available']) {
     *     foreach ($result['issues'] as $issue) {
     *         echo "{$issue['model']->name}: only {$issue['available']} available";
     *     }
     * }
     * ```
     */
    public function validateAvailability(array $items): array
    {
        $issues = [];
        $demand = [];

        foreach ($items as $item) {
            $model = $item['model'];
            $requested = $item['quantity'];

            if ($requested <= 0) {
                throw new InvalidArgumentException('Quantity must be positive');
            }

            $key = $model->getMorphClass() . ':' . $model->getKey();

            if (! isset($demand[$key])) {
                $demand[$key] = ['model' => $model, 'quantity' => 0];
            }

            if ($requested > PHP_INT_MAX - $demand[$key]['quantity']) {
                throw new InvalidArgumentException('Aggregate inventory demand exceeds the supported quantity');
            }

            $demand[$key]['quantity'] += $requested;
        }

        $totals = [];
        $identities = [];

        foreach ($demand as $key => $item) {
            $identities[] = ['type' => $item['model']->getMorphClass(), 'id' => (string) $item['model']->getKey()];
            $totals[$key] = 0;
        }

        foreach ($this->availability->forAllocation($identities) as $row) {
            $key = $row['type'] . ':' . $row['id'];
            $totals[$key] = $this->allowsSplit($demand[$key]['model'])
                ? $totals[$key] + $row['available']
                : max($totals[$key], $row['available']);
        }

        foreach ($demand as $key => $item) {
            $available = $totals[$key] ?? 0;

            if ($available < $item['quantity']) {
                $issues[] = [
                    'model' => $item['model'],
                    'requested' => $item['quantity'],
                    'available' => $available,
                ];
            }
        }

        return [
            'available' => $issues === [],
            'issues' => $issues,
        ];
    }

    /**
     * Clean up expired allocations.
     *
     * Releases all allocations past their expiration time. Call this
     * periodically via a scheduled command to free up reserved stock.
     *
     * @return int Number of allocations cleaned up
     */
    public function cleanupExpired(): int
    {
        $count = 0;

        do {
            $batch = DB::transaction(function (): int {
                $allocations = InventoryOwnerScope::forMutation(
                    InventoryAllocation::query()
                        ->expired()
                        ->whereNull('reservation_group_id')
                        ->orderBy('id')
                        ->limit(100)
                        ->lockForUpdate()
                )->get();

                return $this->cleanupAllocationCollection($allocations);
            }, 3);

            $count += $batch;
        } while ($batch === 100);

        return $count;
    }

    /**
     * Clean up expired allocations across all owners (maintenance).
     *
     * Use this in system-level scheduled tasks that run without
     * owner context. Bypasses owner scoping for maintenance purposes.
     *
     * @return int Number of allocations cleaned up
     */
    public function cleanupExpiredGlobal(): int
    {
        return (int) (new OwnerBatchRunner(InventoryAllocation::class))->run(fn (): int => $this->cleanupExpired());
    }

    /**
     * @param  Collection<int, InventoryAllocation>  $allocations
     */
    private function cleanupAllocationCollection(Collection $allocations): int
    {
        $count = 0;

        foreach ($allocations as $allocation) {
            $this->releaseBalance($allocation);
            if (! $allocation->delete()) {
                throw new RuntimeException('Inventory allocation deletion was cancelled.');
            }
            $count++;
        }

        return $count;
    }

    private function releaseBalance(InventoryAllocation $allocation): void
    {
        if ($allocation->batch_id !== null) {
            app(BatchReservationBalances::class)->release(
                $allocation->batch_id,
                $allocation->inventoryable_type,
                $allocation->inventoryable_id,
                $allocation->location_id,
                $allocation->quantity,
            );
        }

        $this->stock->release($allocation->level_id, $allocation->quantity);
    }

    private function commitBatchBalance(InventoryAllocation $allocation): void
    {
        if ($allocation->batch_id !== null) {
            app(BatchReservationBalances::class)->commit(
                $allocation->batch_id,
                $allocation->inventoryable_type,
                $allocation->inventoryable_id,
                $allocation->location_id,
                $allocation->quantity,
            );
        }
    }

    /**
     * Get the effective allocation strategy for a model.
     */
    public function getStrategy(Model $model): AllocationStrategy
    {
        // Check if model implements InventoryableInterface and has custom strategy
        if (method_exists($model, 'getAllocationStrategy')) {
            $strategy = $model->getAllocationStrategy();

            if ($strategy !== null) {
                return $strategy;
            }
        }

        // Fall back to global config
        $global = config('inventory.allocation_strategy', 'priority');

        return AllocationStrategy::from($global);
    }
}
