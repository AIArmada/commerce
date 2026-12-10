<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Stock\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Inventory\Enums\AlertStatus;
use AIArmada\Inventory\Features\Stock\Events\LowInventoryDetected;
use AIArmada\Inventory\Features\Stock\Events\MaxStockExceeded;
use AIArmada\Inventory\Features\Stock\Events\OutOfInventory;
use AIArmada\Inventory\Features\Stock\Events\SafetyStockBreached;
use AIArmada\Inventory\Features\Stock\Events\StockRestored;
use AIArmada\Inventory\Features\Stock\Models\InventoryLevel;
use AIArmada\Inventory\Support\InventoryOwnerScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

final readonly class StockThresholdService
{
    public function evaluateThresholds(InventoryLevel $level): AlertStatus
    {
        return DB::transaction(function () use ($level): AlertStatus {
            $query = InventoryLevel::query();

            if (InventoryOwnerScope::isEnabled()) {
                $owner = InventoryOwnerScope::resolveOwner();
                OwnerContext::assertResolvedOrExplicitGlobal($owner);
                $query->forOwner($owner, false);
            }

            $record = $query->whereKey($level->getKey())->lockForUpdate()->firstOrFail();
            $previousStatus = $record->alert_status !== null
                ? AlertStatus::from($record->alert_status)
                : AlertStatus::None;

            $newStatus = $this->calculateStatus($record);

            if ($newStatus !== $previousStatus) {
                $this->updateAlertStatus($record, $newStatus);
                $this->dispatchStatusEvents($record, $previousStatus, $newStatus);
            }

            $level->refresh();

            return $newStatus;
        });
    }

    public function calculateStatus(InventoryLevel $level): AlertStatus
    {
        $available = $level->available;
        $onHand = $level->quantity_on_hand;

        if ($available <= 0) {
            return AlertStatus::OutOfStock;
        }

        if ($level->safety_stock !== null && $available <= $level->safety_stock) {
            return AlertStatus::SafetyBreached;
        }

        $reorderPoint = $level->reorder_point ?? config('inventory.default_reorder_point', 10);

        if ($available <= $reorderPoint) {
            return AlertStatus::LowStock;
        }

        if ($level->max_stock !== null && $onHand > $level->max_stock) {
            return AlertStatus::OverStock;
        }

        return AlertStatus::None;
    }

    public function needsAttention(InventoryLevel $level): bool
    {
        $status = $this->calculateStatus($level);

        return $status !== AlertStatus::None && $status !== AlertStatus::OverStock;
    }

    /**
     * @return Collection<int, InventoryLevel>
     */
    public function getLevelsNeedingReorder(): Collection
    {
        $query = InventoryOwnerScope::applyToLocationQuery(
            InventoryLevel::query()
                ->whereIn('alert_status', [
                    AlertStatus::LowStock->value,
                    AlertStatus::SafetyBreached->value,
                    AlertStatus::OutOfStock->value,
                ])
                ->with('location')
        );

        return $query->get();
    }

    public function getSuggestedReorderQuantity(InventoryLevel $level): int
    {
        $targetStock = $level->max_stock
            ?? ($level->reorder_point ?? (int) config('inventory.default_reorder_point', 10)) * 2;

        $currentStock = $level->quantity_on_hand;

        return max(0, $targetStock - $currentStock);
    }

    public function wouldExceedMaxStock(InventoryLevel $level, int $quantity): bool
    {
        if ($level->max_stock === null) {
            return false;
        }

        return ($level->quantity_on_hand + $quantity) > $level->max_stock;
    }

    public function getReceivableQuantity(InventoryLevel $level, int $desired): int
    {
        if ($level->max_stock === null) {
            return $desired;
        }

        $space = max(0, $level->max_stock - $level->quantity_on_hand);

        return min($desired, $space);
    }

    /**
     * @param  iterable<InventoryLevel>  $levels
     * @return array<string, AlertStatus>
     */
    public function bulkEvaluate(iterable $levels): array
    {
        $results = [];

        foreach ($levels as $level) {
            $results[$level->id] = $this->evaluateThresholds($level);
        }

        return $results;
    }

    /**
     * @return array{
     *     available: int,
     *     on_hand: int,
     *     reserved: int,
     *     reorder_point: int|null,
     *     safety_stock: int|null,
     *     max_stock: int|null,
     *     status: AlertStatus,
     *     suggested_reorder: int
     * }
     */
    public function getThresholdSummary(InventoryLevel $level): array
    {
        return [
            'available' => $level->available,
            'on_hand' => $level->quantity_on_hand,
            'reserved' => $level->quantity_reserved,
            'reorder_point' => $level->reorder_point,
            'safety_stock' => $level->safety_stock,
            'max_stock' => $level->max_stock,
            'status' => $this->calculateStatus($level),
            'suggested_reorder' => $this->getSuggestedReorderQuantity($level),
        ];
    }

    private function updateAlertStatus(InventoryLevel $level, AlertStatus $status): void
    {
        $level->update([
            'alert_status' => $status->value,
            'last_alert_at' => CarbonImmutable::now(),
        ]);
    }

    private function dispatchStatusEvents(
        InventoryLevel $level,
        AlertStatus $previousStatus,
        AlertStatus $newStatus
    ): void {
        $inventoryable = $level->inventoryable;

        if (! $inventoryable instanceof Model) {
            return;
        }

        if ($this->isRestoredStatus($previousStatus, $newStatus)) {
            Event::dispatch(new StockRestored($inventoryable, $level, $previousStatus));

            return;
        }

        match ($newStatus) {
            AlertStatus::OutOfStock => Event::dispatch(new OutOfInventory($inventoryable, $level)),
            AlertStatus::SafetyBreached => Event::dispatch(new SafetyStockBreached($inventoryable, $level, $previousStatus)),
            AlertStatus::LowStock => Event::dispatch(new LowInventoryDetected($inventoryable, $level)),
            AlertStatus::OverStock => Event::dispatch(new MaxStockExceeded($inventoryable, $level)),
            default => null,
        };
    }

    private function isRestoredStatus(AlertStatus $previous, AlertStatus $new): bool
    {
        $criticalStatuses = [AlertStatus::OutOfStock, AlertStatus::SafetyBreached, AlertStatus::LowStock];

        return in_array($previous, $criticalStatuses, true)
            && ($new === AlertStatus::None || $new === AlertStatus::OverStock);
    }
}
