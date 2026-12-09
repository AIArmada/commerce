<?php

declare(strict_types=1);

namespace AIArmada\FilamentInventory\Queries;

use AIArmada\FilamentInventory\Persistence\InventoryStatsCache;
use AIArmada\FilamentInventory\Resources\InventoryLevelResource;
use AIArmada\Inventory\Features\Stock\Api\StockApi;
use AIArmada\Inventory\Support\InventoryOwnerScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final readonly class InventoryStatsAggregator
{
    public function __construct(
        private StockApi $stock,
    ) {}

    /**
     * Get overview statistics from the domain reporting service.
     *
     * @return array{total_locations: int, active_locations: int, total_skus: int, total_on_hand: int, total_reserved: int, active_allocations: int}
     */
    public function overview(): array
    {
        return $this->stock->overview();
    }

    /**
     * Get movement statistics from the domain reporting service.
     *
     * @return array{receipts: int, shipments: int, transfers: int, adjustments: int, total: int}
     */
    public function movementStats(int $days = 30): array
    {
        return $this->stock->movementStats($days);
    }

    public function lowInventoryCount(?int $threshold = null): int
    {
        return $this->stock->lowInventoryCount($threshold);
    }

    public function outOfStockCount(): int
    {
        return $this->stock->outOfStockCount();
    }

    /**
     * Get overview stats for the widget.
     *
     * @return array{active_locations: int, total_skus: int, total_on_hand: int, total_reserved: int, total_available: int, low_stock_count: int}
     */
    public function getOverviewStats(): array
    {
        return app(InventoryStatsCache::class)->remember('overview_stats', function (): array {
            $overview = $this->stock->overview();

            return [
                'active_locations' => $overview['active_locations'],
                'total_skus' => $overview['total_skus'],
                'total_on_hand' => $overview['total_on_hand'],
                'total_reserved' => $overview['total_reserved'],
                'total_available' => $overview['total_on_hand'] - $overview['total_reserved'],
                'low_stock_count' => $this->stock->lowStockCount(),
            ];
        });
    }

    public function lowStockCount(): int
    {
        return app(InventoryStatsCache::class)->remember('low_stock_count', fn (): int => $this->stock->lowStockCount());
    }

    /**
     * Get low stock query for the widget table.
     *
     * @return Builder<Model>
     */
    public function getLowStockQuery(): Builder
    {
        $model = InventoryLevelResource::getModel();

        return InventoryOwnerScope::applyToLocationQuery($model::query())
            ->with('location')
            ->whereHas('location', fn (Builder $query): Builder => InventoryOwnerScope::applyToLocationQuery($query)->where('is_active', true))
            ->whereRaw('quantity_on_hand - quantity_reserved <= reorder_point')
            ->where('reorder_point', '>', 0)
            ->select('*')
            ->selectRaw('(reorder_point - CASE WHEN quantity_on_hand > quantity_reserved THEN quantity_on_hand - quantity_reserved ELSE 0 END) AS deficit')
            ->orderByDesc('deficit')
            ->orderBy('id');
    }

    public function clearCache(): void
    {
        app(InventoryStatsCache::class)->clearCache();
    }
}
