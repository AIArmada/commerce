<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Backorders\Persistence;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Inventory\Enums\BackorderPriority;
use AIArmada\Inventory\Features\Backorders\Models\InventoryBackorder;
use AIArmada\Inventory\Features\Backorders\States\Cancelled;
use AIArmada\Inventory\Features\Backorders\States\Expired;
use AIArmada\Inventory\Features\Backorders\States\Fulfilled;
use AIArmada\Inventory\Features\Backorders\States\PartiallyFulfilled;
use AIArmada\Inventory\Features\Backorders\States\Pending;
use AIArmada\Inventory\Features\Stock\Api\StockAvailability;
use AIArmada\Inventory\Features\Stock\Models\InventoryLocation;
use AIArmada\Inventory\Support\InventoryOwnerScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use RuntimeException;

final class BackorderService
{
    /**
     * Create a new backorder.
     */
    public function create(
        Model $model,
        int $quantity,
        ?string $locationId = null,
        ?string $orderId = null,
        ?string $customerId = null,
        BackorderPriority $priority = BackorderPriority::Normal,
        ?CarbonImmutable $promisedAt = null,
        ?string $notes = null
    ): InventoryBackorder {
        if ($quantity <= 0) {
            throw new InvalidArgumentException('Backorder quantity must be positive.');
        }

        if (! $model->exists || $model->getKey() === null) {
            throw new InvalidArgumentException('A persisted inventory item is required.');
        }

        $this->assertOwnerContext();
        $this->assertWritableLocation($locationId);

        $backorder = new InventoryBackorder([
            'inventoryable_type' => $model->getMorphClass(),
            'inventoryable_id' => $model->getKey(),
            'location_id' => $locationId,
            'order_id' => $orderId,
            'customer_id' => $customerId,
            'quantity_requested' => $quantity,
            'quantity_fulfilled' => 0,
            'quantity_cancelled' => 0,
            'status' => Pending::class,
            'priority' => $priority,
            'requested_at' => CarbonImmutable::now(),
            'promised_at' => $promisedAt,
            'notes' => $notes,
        ]);

        if (! $backorder->save()) {
            throw new RuntimeException('Backorder creation was cancelled.');
        }

        return $backorder;
    }

    /**
     * Fulfill backorder when stock becomes available.
     */
    public function fulfill(InventoryBackorder $backorder, int $quantity): bool
    {
        if ($quantity <= 0) {
            throw new InvalidArgumentException('Fulfillment quantity must be positive.');
        }

        return $this->mutate($backorder, fn (InventoryBackorder $locked): bool => $this->fulfillLocked($locked, $quantity));
    }

    /**
     * Cancel a backorder.
     */
    public function cancel(InventoryBackorder $backorder, ?int $quantity = null, ?string $reason = null): bool
    {
        if ($quantity !== null && $quantity <= 0) {
            throw new InvalidArgumentException('Cancellation quantity must be positive.');
        }

        return $this->mutate($backorder, fn (InventoryBackorder $locked): bool => $this->cancelLocked($locked, $quantity, $reason));
    }

    /**
     * Get open backorders for a model.
     *
     * @return Collection<int, InventoryBackorder>
     */
    public function getOpenBackorders(Model $model): Collection
    {
        $query = InventoryBackorder::query()
            ->forModel($model)
            ->whereIn('status', InventoryBackorder::openStatuses())
            ->byPriority()
            ->orderBy('requested_at');

        $this->applyOwnerScopeToBackorderQuery($query);

        return $query->get();
    }

    /**
     * Get all open backorders by priority.
     *
     * @return Collection<int, InventoryBackorder>
     */
    public function getAllOpenBackorders(): Collection
    {
        $query = InventoryBackorder::query()
            ->whereIn('status', InventoryBackorder::openStatuses())
            ->byPriority()
            ->orderBy('requested_at');

        $this->applyOwnerScopeToBackorderQuery($query);

        return $query->get();
    }

    /**
     * Get overdue backorders.
     *
     * @return Collection<int, InventoryBackorder>
     */
    public function getOverdueBackorders(): Collection
    {
        $query = InventoryBackorder::query()
            ->overdue()
            ->byPriority();

        $this->applyOwnerScopeToBackorderQuery($query);

        return $query->get();
    }

    /**
     * Get backorders due within days.
     *
     * @return Collection<int, InventoryBackorder>
     */
    public function getBackordersDueWithin(int $days): Collection
    {
        $query = InventoryBackorder::query()
            ->dueWithin($days)
            ->byPriority();

        $this->applyOwnerScopeToBackorderQuery($query);

        return $query->get();
    }

    /**
     * Auto-fulfill backorders when stock is received.
     *
     * @return array{fulfilled: int, backorders_updated: int}
     */
    public function autoFulfill(Model $model, int $availableQuantity, ?string $locationId = null): array
    {
        $this->assertOwnerContext();

        if ($availableQuantity < 0) {
            throw new InvalidArgumentException('Available quantity cannot be negative.');
        }

        return (new InventoryBackorder)->getConnection()->transaction(function () use ($model, $availableQuantity, $locationId): array {
            $query = InventoryBackorder::query()
                ->forModel($model)
                ->whereIn('status', InventoryBackorder::openStatuses())
                ->byPriority()
                ->orderBy('requested_at');

            if (InventoryOwnerScope::isEnabled()) {
                $query->forOwner(InventoryOwnerScope::resolveOwner(), false);
            }

            if ($locationId !== null) {
                $this->assertWritableLocation($locationId);

                $query->where(function ($q) use ($locationId): void {
                    $q->where('location_id', $locationId)
                        ->orWhereNull('location_id');
                });
            }

            $backorders = $query->orderBy('id')->lockForUpdate()->get();

            $totalFulfilled = 0;
            $backordersUpdated = 0;
            $remaining = $availableQuantity;

            foreach ($backorders as $backorder) {
                if ($remaining <= 0) {
                    break;
                }

                $needed = $backorder->quantityRemaining();
                $fulfillQty = min($needed, $remaining);

                if ($fulfillQty <= 0) {
                    continue;
                }

                if (! $this->fulfillLocked($backorder, $fulfillQty)) {
                    throw new RuntimeException('Automatic backorder fulfillment was cancelled.');
                }

                $totalFulfilled += $fulfillQty;
                $remaining -= $fulfillQty;
                $backordersUpdated++;
            }

            return [
                'fulfilled' => $totalFulfilled,
                'backorders_updated' => $backordersUpdated,
            ];
        });
    }

    /**
     * Escalate overdue backorders.
     */
    public function escalateOverdue(): int
    {
        $this->assertOwnerContext();
        $escalated = 0;

        InventoryOwnerScope::forMutation(InventoryBackorder::query())
            ->overdue()
            ->reorder()
            ->chunkById(500, function (Collection $chunk) use (&$escalated): void {
                $ids = array_values(array_map(static fn (int | string $id): string => (string) $id, $chunk->modelKeys()));
                $this->mutateByIds($ids, function (InventoryBackorder $locked) use (&$escalated): void {
                    if ($locked->isOverdue()
                        && $locked->priority !== BackorderPriority::Urgent
                        && $this->escalateLocked($locked)) {
                        $escalated++;
                    }
                });
            });

        return $escalated;
    }

    /**
     * Expire old backorders.
     */
    public function expireOld(int $daysOld = 90): int
    {
        if ($daysOld < 0) {
            throw new InvalidArgumentException('Backorder expiry age must be non-negative.');
        }

        $this->assertOwnerContext();
        $cutoff = CarbonImmutable::now()->subDays($daysOld);
        $expired = 0;

        InventoryOwnerScope::forMutation(InventoryBackorder::query())
            ->whereIn('status', InventoryBackorder::openStatuses())
            ->where('requested_at', '<', $cutoff)
            ->chunkById(500, function (Collection $chunk) use ($cutoff, &$expired): void {
                $ids = array_values(array_map(static fn (int | string $id): string => (string) $id, $chunk->modelKeys()));
                $this->mutateByIds($ids, function (InventoryBackorder $locked) use ($cutoff, &$expired): void {
                    if ($locked->requested_at < $cutoff && $this->expireLocked($locked)) {
                        $expired++;
                    }
                });
            });

        return $expired;
    }

    /**
     * Get backorder statistics.
     *
     * @return array{total_open: int, total_quantity: int, overdue: int, by_priority: array<string, int>}
     */
    public function getStatistics(): array
    {
        $openBackordersQuery = InventoryBackorder::query()->whereIn('status', InventoryBackorder::openStatuses());
        $this->applyOwnerScopeToBackorderQuery($openBackordersQuery);

        $aggregate = (clone $openBackordersQuery)
            ->toBase()
            ->selectRaw('COUNT(*) AS total_open')
            ->selectRaw('COALESCE(SUM(quantity_requested - quantity_fulfilled - quantity_cancelled), 0) AS total_quantity')
            ->selectRaw('SUM(CASE WHEN promised_at IS NOT NULL AND promised_at < ? THEN 1 ELSE 0 END) AS overdue', [CarbonImmutable::now()])
            ->first();

        $byPriority = [];

        foreach (BackorderPriority::cases() as $priority) {
            $byPriority[$priority->value] = 0;
        }

        $priorityRows = (clone $openBackordersQuery)
            ->toBase()
            ->select('priority')
            ->selectRaw('COUNT(*) AS aggregate')
            ->groupBy('priority')
            ->pluck('aggregate', 'priority');

        foreach ($priorityRows as $priority => $count) {
            $byPriority[(string) $priority] = (int) $count;
        }

        return [
            'total_open' => (int) ($aggregate->total_open ?? 0),
            'total_quantity' => (int) ($aggregate->total_quantity ?? 0),
            'overdue' => (int) ($aggregate->overdue ?? 0),
            'by_priority' => $byPriority,
        ];
    }

    /**
     * Get backorders that can be fulfilled with current inventory.
     *
     * @return Collection<int, InventoryBackorder>
     */
    public function getFulfillableBackorders(): Collection
    {
        $backordersQuery = InventoryBackorder::query()
            ->whereIn('status', InventoryBackorder::openStatuses())
            ->byPriority()
            ->orderBy('requested_at');

        $this->applyOwnerScopeToBackorderQuery($backordersQuery);

        $backorders = $backordersQuery->get();

        $items = $backorders->map(static fn (InventoryBackorder $backorder): array => [
            'type' => $backorder->inventoryable_type,
            'id' => $backorder->inventoryable_id,
        ])->values()->all();

        $totals = [];
        $locations = [];

        foreach (app(StockAvailability::class)->byItem(array_values($items)) as $row) {
            $key = serialize([$row['type'], $row['id']]);
            $totals[$key] = ($totals[$key] ?? 0) + $row['available'];
            $locations[$key][$row['location_id']] = $row['available'];
        }

        return $backorders->filter(static function (InventoryBackorder $backorder) use ($totals, $locations): bool {
            $key = serialize([$backorder->inventoryable_type, $backorder->inventoryable_id]);
            $available = $backorder->location_id === null
                ? ($totals[$key] ?? 0)
                : ($locations[$key][$backorder->location_id] ?? 0);

            return $available >= $backorder->quantityRemaining();
        });
    }

    /**
     * Update promised date.
     */
    public function updatePromisedDate(InventoryBackorder $backorder, CarbonImmutable $promisedAt): bool
    {
        return $this->mutate($backorder, fn (InventoryBackorder $locked): bool => $locked->update(['promised_at' => $promisedAt]));
    }

    /**
     * Get total backordered quantity for a model.
     */
    public function getTotalBackorderedQuantity(Model $model): int
    {
        $query = InventoryBackorder::query()
            ->forModel($model)
            ->whereIn('status', InventoryBackorder::openStatuses())
            ->selectRaw('SUM(quantity_requested - quantity_fulfilled - quantity_cancelled) as total');

        $this->applyOwnerScopeToBackorderQuery($query);

        return (int) $query->value('total');
    }

    public function expire(InventoryBackorder $backorder): bool
    {
        return $this->mutate($backorder, fn (InventoryBackorder $locked): bool => $this->expireLocked($locked));
    }

    public function escalate(InventoryBackorder $backorder): bool
    {
        return $this->mutate($backorder, fn (InventoryBackorder $locked): bool => $this->escalateLocked($locked));
    }

    /**
     * Fulfill a portion of the backorder.
     */
    private function fulfillLocked(InventoryBackorder $backorder, int $quantity): bool
    {
        if (! $backorder->canFulfill()) {
            return false;
        }

        $quantity = min($quantity, $backorder->quantityRemaining());

        $newFulfilled = $backorder->quantity_fulfilled + $quantity;
        $newStatus = $newFulfilled >= $backorder->quantity_requested - $backorder->quantity_cancelled
            ? Fulfilled::class
            : PartiallyFulfilled::class;

        return $backorder->update([
            'quantity_fulfilled' => $newFulfilled,
            'status' => $newStatus,
            'fulfilled_at' => $newStatus === Fulfilled::class ? CarbonImmutable::now() : null,
        ]);
    }

    /**
     * Cancel a portion or all of the backorder.
     */
    private function cancelLocked(InventoryBackorder $backorder, ?int $quantity, ?string $reason): bool
    {
        if (! $backorder->canCancel() || $backorder->quantityRemaining() <= 0) {
            return false;
        }

        $quantity = $quantity ?? $backorder->quantityRemaining();
        $quantity = min($quantity, $backorder->quantityRemaining());

        $newCancelled = $backorder->quantity_cancelled + $quantity;
        $remaining = $backorder->quantity_requested - $backorder->quantity_fulfilled - $newCancelled;

        $newStatus = $remaining <= 0
            ? Cancelled::class
            : $backorder->status;

        $metadata = $backorder->metadata ?? [];
        if ($reason) {
            $metadata['cancellation_reason'] = $reason;
        }

        return $backorder->update([
            'quantity_cancelled' => $newCancelled,
            'status' => $newStatus,
            'cancelled_at' => $newStatus === Cancelled::class ? CarbonImmutable::now() : null,
            'metadata' => $metadata,
        ]);
    }

    /**
     * Mark as expired.
     */
    private function expireLocked(InventoryBackorder $backorder): bool
    {
        if (! $backorder->isOpen()) {
            return false;
        }

        return $backorder->update([
            'status' => Expired::class,
            'cancelled_at' => CarbonImmutable::now(),
        ]);
    }

    /**
     * Escalate priority.
     */
    private function escalateLocked(InventoryBackorder $backorder): bool
    {
        if (! $backorder->isOpen() || $backorder->priority === BackorderPriority::Urgent) {
            return false;
        }

        $newPriority = match ($backorder->priority) {
            BackorderPriority::Low => BackorderPriority::Normal,
            BackorderPriority::Normal => BackorderPriority::High,
            BackorderPriority::High => BackorderPriority::Urgent,
        };

        return $backorder->update(['priority' => $newPriority]);
    }

    /** @param callable(InventoryBackorder): bool $operation */
    private function mutate(InventoryBackorder $backorder, callable $operation): bool
    {
        $this->assertOwnerContext();

        return (new InventoryBackorder)->getConnection()->transaction(function () use ($backorder, $operation): bool {
            $query = InventoryBackorder::query()->whereKey($backorder->getKey());

            if (InventoryOwnerScope::isEnabled()) {
                $query->forOwner(InventoryOwnerScope::resolveOwner(), false);
            }

            return $operation($query->lockForUpdate()->firstOrFail());
        });
    }

    private function assertOwnerContext(): void
    {
        if (InventoryOwnerScope::isEnabled()) {
            OwnerContext::assertResolvedOrExplicitGlobal(InventoryOwnerScope::resolveOwner());
        }
    }

    private function assertWritableLocation(?string $locationId): void
    {
        if ($locationId === null) {
            return;
        }

        $isWritable = InventoryOwnerScope::forMutation(InventoryLocation::query())
            ->whereKey($locationId)
            ->where('is_active', true)
            ->exists();

        if (! $isWritable) {
            throw new InvalidArgumentException('Invalid location for current owner');
        }
    }

    /**
     * @param  list<string>  $ids
     * @param  callable(InventoryBackorder): void  $operation
     */
    private function mutateByIds(array $ids, callable $operation): void
    {
        if ($ids === []) {
            return;
        }

        (new InventoryBackorder)->getConnection()->transaction(function () use ($ids, $operation): void {
            $query = InventoryBackorder::query()->whereKey($ids)->orderBy('id');

            if (InventoryOwnerScope::isEnabled()) {
                $query->forOwner(InventoryOwnerScope::resolveOwner(), false);
            }

            foreach ($query->lockForUpdate()->get() as $backorder) {
                $operation($backorder);
            }
        });
    }

    /**
     * @param  Builder<InventoryBackorder>  $query
     */
    private function applyOwnerScopeToBackorderQuery(Builder $query): void
    {
        if (! InventoryOwnerScope::isEnabled()) {
            return;
        }

        $owner = InventoryOwnerScope::resolveOwner();
        OwnerContext::assertResolvedOrExplicitGlobal($owner);

        $query->forOwner($owner, InventoryOwnerScope::includeGlobal())
            ->where(function (Builder $builder): void {
                $builder->whereNull('location_id')
                    ->orWhereHas('location', fn (Builder $location): Builder => InventoryOwnerScope::applyToLocationQuery($location));
            });
    }
}
