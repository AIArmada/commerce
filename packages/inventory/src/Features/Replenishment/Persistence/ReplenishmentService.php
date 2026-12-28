<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Replenishment\Persistence;

use AIArmada\CommerceSupport\Support\IdentifierExpression;
use AIArmada\Inventory\Enums\ReorderSuggestionStatus;
use AIArmada\Inventory\Enums\ReorderUrgency;
use AIArmada\Inventory\Features\Replenishment\Actions\AdvanceReorderSuggestion;
use AIArmada\Inventory\Features\Replenishment\Actions\ApproveReorderSuggestion;
use AIArmada\Inventory\Features\Replenishment\Models\InventoryDemandHistory;
use AIArmada\Inventory\Features\Replenishment\Models\InventoryReorderSuggestion;
use AIArmada\Inventory\Features\Replenishment\Models\InventorySupplierLeadtime;
use AIArmada\Inventory\Features\Stock\Api\LocationVisibility;
use AIArmada\Inventory\Features\Stock\Api\ReorderStock;
use AIArmada\Inventory\Features\Stock\Api\ReorderStockLevel;
use AIArmada\Inventory\Support\InventoryOwnerScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use OverflowException;
use RuntimeException;

final class ReplenishmentService
{
    private const int CANDIDATE_CHUNK_SIZE = 100;

    public function __construct(
        private DemandForecastService $demandForecastService
    ) {}

    /**
     * Generate reorder suggestions for all items below reorder point.
     *
     * @return Collection<int, InventoryReorderSuggestion>
     */
    public function generateSuggestions(?string $locationId = null): Collection
    {
        if ($locationId !== null && InventoryOwnerScope::isEnabled()) {
            $isAllowed = app(LocationVisibility::class)->isWritable($locationId);

            if (! $isAllowed) {
                throw new InvalidArgumentException('Invalid location for current owner');
            }
        }

        $suggestions = new Collection;
        $chunk = [];

        foreach (app(ReorderStock::class)->candidates($locationId) as $level) {
            $chunk[] = $level;

            if (count($chunk) >= self::CANDIDATE_CHUNK_SIZE) {
                $this->processCandidateChunk($chunk, $suggestions);
                $chunk = [];
            }
        }

        if ($chunk !== []) {
            $this->processCandidateChunk($chunk, $suggestions);
        }

        return $suggestions;
    }

    /**
     * Create a reorder suggestion for a specific model.
     */
    public function createSuggestion(
        Model $model,
        string $levelId
    ): ?InventoryReorderSuggestion {
        return DB::transaction(function () use ($model, $levelId): ?InventoryReorderSuggestion {
            $level = app(ReorderStock::class)->locked($levelId);

            if ($level->inventoryableType !== $model->getMorphClass() || $level->inventoryableId !== (string) $model->getKey()) {
                throw new InvalidArgumentException('Stock level does not belong to the requested inventory item.');
            }

            if ($this->hasActionableSuggestion($level, $model)) {
                return null;
            }

            $supplier = $this->getPrimarySupplier($model);
            $averageDailyDemand = $this->demandForecastService->calculateAverageDailyDemand(
                $model,
                30,
                $level->locationId
            );

            return $this->persistSuggestion($level, $model, $supplier, $averageDailyDemand);
        });
    }

    /**
     * @param  list<ReorderStockLevel>  $candidates
     * @param  Collection<int, InventoryReorderSuggestion>  $suggestions
     */
    private function processCandidateChunk(array $candidates, Collection $suggestions): void
    {
        if ($candidates === []) {
            return;
        }

        DB::transaction(function () use ($candidates, $suggestions): void {
            $ids = array_map(static fn (ReorderStockLevel $level): string => $level->id, $candidates);
            $lockedLevels = app(ReorderStock::class)->lockedMany($ids);

            if ($lockedLevels === []) {
                return;
            }

            $entries = $this->resolveModelEntries($lockedLevels);

            if ($entries === []) {
                return;
            }

            $suppliers = $this->loadPrimarySuppliers($entries);
            $existingKeys = $this->loadExistingSuggestionKeys($entries);
            $demandAverages = $this->loadAverageDailyDemand($entries);

            foreach ($entries as $entry) {
                $level = $entry['level'];
                $suggestionKey = $this->suggestionKey($level);

                if (isset($existingKeys[$suggestionKey])) {
                    continue;
                }

                $suggestions->push($this->persistSuggestion(
                    $level,
                    $entry['model'],
                    $suppliers[$this->inventoryableKey($level)] ?? null,
                    $demandAverages[$suggestionKey] ?? 0.0,
                ));
            }
        });
    }

    /**
     * @param  list<ReorderStockLevel>  $levels
     * @return list<array{level: ReorderStockLevel, model: Model}>
     */
    private function resolveModelEntries(array $levels): array
    {
        $idsByType = [];

        foreach ($levels as $level) {
            $idsByType[$level->inventoryableType][] = $level->inventoryableId;
        }

        $models = [];

        foreach ($idsByType as $type => $ids) {
            $class = Relation::getMorphedModel($type) ?? $type;

            if (! is_a($class, Model::class, true)) {
                continue;
            }

            foreach ($class::query()->whereKey(array_values(array_unique($ids)))->get() as $model) {
                $models[$type . ':' . (string) $model->getKey()] = $model;
            }
        }

        $entries = [];

        foreach ($levels as $level) {
            $model = $models[$this->inventoryableKey($level)] ?? null;

            if (! $model instanceof Model) {
                continue;
            }

            if ($level->inventoryableType !== $model->getMorphClass()
                || $level->inventoryableId !== (string) $model->getKey()) {
                throw new InvalidArgumentException('Stock level does not belong to the requested inventory item.');
            }

            $entries[] = ['level' => $level, 'model' => $model];
        }

        return $entries;
    }

    /**
     * @param  list<array{level: ReorderStockLevel, model: Model}>  $entries
     * @return array<string, InventorySupplierLeadtime>
     */
    private function loadPrimarySuppliers(array $entries): array
    {
        $pairs = [];

        foreach ($entries as $entry) {
            $level = $entry['level'];
            $pairs[$this->inventoryableKey($level)] = [
                'type' => $level->inventoryableType,
                'id' => $level->inventoryableId,
            ];
        }

        if ($pairs === []) {
            return [];
        }

        $query = InventoryOwnerScope::forMutation(
            InventorySupplierLeadtime::query()->active()
        )->where(function (Builder $query) use ($pairs): void {
            foreach ($pairs as $pair) {
                $query->orWhere(function (Builder $match) use ($pair): void {
                    $match->where('inventoryable_type', $pair['type'])
                        ->where('inventoryable_id', $pair['id']);
                });
            }
        })->orderByDesc('is_primary')
            ->orderBy('lead_time_days')
            ->orderBy('id');

        $suppliers = [];

        foreach ($query->get() as $supplier) {
            $key = $supplier->inventoryable_type . ':' . (string) $supplier->inventoryable_id;

            if (! isset($suppliers[$key])) {
                $suppliers[$key] = $supplier;
            }
        }

        return $suppliers;
    }

    /**
     * @param  list<array{level: ReorderStockLevel, model: Model}>  $entries
     * @return array<string, true>
     */
    private function loadExistingSuggestionKeys(array $entries): array
    {
        $pairs = [];

        foreach ($entries as $entry) {
            $level = $entry['level'];
            $pairs[$this->suggestionKey($level)] = [
                'type' => $level->inventoryableType,
                'id' => $level->inventoryableId,
                'location' => $level->locationId,
            ];
        }

        if ($pairs === []) {
            return [];
        }

        $query = InventoryReorderSuggestion::query()
            ->actionable()
            ->where(function (Builder $query) use ($pairs): void {
                foreach ($pairs as $pair) {
                    $query->orWhere(function (Builder $match) use ($pair): void {
                        $match->where('inventoryable_type', $pair['type'])
                            ->where('inventoryable_id', $pair['id'])
                            ->where('location_id', $pair['location']);
                    });
                }
            });

        if (InventoryOwnerScope::isEnabled()) {
            $query->forOwner(InventoryOwnerScope::resolveOwner(), false);
        }

        $keys = [];

        foreach ($query->get(['inventoryable_type', 'inventoryable_id', 'location_id']) as $suggestion) {
            $keys[$suggestion->inventoryable_type . ':' . (string) $suggestion->inventoryable_id . ':' . (string) $suggestion->location_id] = true;
        }

        return $keys;
    }

    /**
     * @param  list<array{level: ReorderStockLevel, model: Model}>  $entries
     * @return array<string, float>
     */
    private function loadAverageDailyDemand(array $entries): array
    {
        $pairs = [];

        foreach ($entries as $entry) {
            $level = $entry['level'];
            $pairs[$this->suggestionKey($level)] = [
                'type' => $level->inventoryableType,
                'id' => $level->inventoryableId,
                'location' => $level->locationId,
            ];
        }

        if ($pairs === []) {
            return [];
        }

        $query = InventoryOwnerScope::applyToLocationQuery(
            InventoryDemandHistory::query()
                ->daily()
                ->lastDays(30)
        );

        if (InventoryOwnerScope::isEnabled()) {
            $includeNullLocation = InventoryOwnerScope::includeGlobal() || InventoryOwnerScope::isCurrentContextGlobalOnly();

            if (! $includeNullLocation) {
                $query->whereNotNull('location_id');
            }
        }

        $query->where(function (Builder $query) use ($pairs): void {
            foreach ($pairs as $pair) {
                $query->orWhere(function (Builder $match) use ($pair): void {
                    $match->where('inventoryable_type', $pair['type'])
                        ->where('inventoryable_id', $pair['id'])
                        ->where('location_id', $pair['location']);
                });
            }
        });

        $rows = $query->toBase()
            ->selectRaw('inventoryable_type, inventoryable_id, location_id, SUM(quantity_demanded) AS total_demanded')
            ->groupBy('inventoryable_type', 'inventoryable_id', 'location_id')
            ->get();

        $averages = [];

        foreach ($rows as $row) {
            $key = (string) $row->inventoryable_type . ':' . (string) $row->inventoryable_id . ':' . (string) $row->location_id;
            $averages[$key] = (float) $row->total_demanded / 30;
        }

        return $averages;
    }

    private function hasActionableSuggestion(ReorderStockLevel $level, Model $model): bool
    {
        $existing = InventoryReorderSuggestion::query()
            ->forModel($model)
            ->where('location_id', $level->locationId)
            ->actionable();

        if (InventoryOwnerScope::isEnabled()) {
            $existing->forOwner(InventoryOwnerScope::resolveOwner(), false);
        }

        return $existing->exists();
    }

    private function persistSuggestion(
        ReorderStockLevel $level,
        Model $model,
        ?InventorySupplierLeadtime $supplier,
        float $averageDailyDemand,
    ): InventoryReorderSuggestion {
        $leadTimeDays = $supplier->lead_time_days ?? $level->leadTimeDays ?? 7;

        $avgDailyDemand = (int) ceil($averageDailyDemand);

        if ($avgDailyDemand === 0) {
            $avgDailyDemand = 1;
        }

        $currentStock = $level->available;
        $reorderPoint = ($level->safetyStock ?? 0) + ($avgDailyDemand * $leadTimeDays);
        $daysUntilStockout = (int) floor($currentStock / $avgDailyDemand);
        $expectedStockout = today()->addDays($daysUntilStockout);

        $eoq = $this->calculateEOQ($model, $avgDailyDemand, $supplier);
        $suggestedQuantity = $this->calculateSuggestedQuantity($level, $avgDailyDemand, $leadTimeDays, $eoq);

        if ($supplier !== null) {
            $suggestedQuantity = $supplier->roundToOrderMultiple($suggestedQuantity);
        }

        $urgency = ReorderUrgency::fromDaysUntilStockout($daysUntilStockout, $leadTimeDays);

        $suggestion = InventoryReorderSuggestion::create([
            'inventoryable_type' => $model->getMorphClass(),
            'inventoryable_id' => $model->getKey(),
            'location_id' => $level->locationId,
            'supplier_leadtime_id' => $supplier?->id,
            'status' => ReorderSuggestionStatus::Pending,
            'current_stock' => $currentStock,
            'reorder_point' => $reorderPoint,
            'suggested_quantity' => $suggestedQuantity,
            'economic_order_quantity' => $eoq,
            'average_daily_demand' => $avgDailyDemand,
            'lead_time_days' => $leadTimeDays,
            'expected_stockout_date' => $expectedStockout,
            'urgency' => $urgency,
            'trigger_reason' => 'Stock below reorder point',
            'calculation_details' => [
                'safety_stock' => $level->safetyStock,
                'max_stock' => $level->maxStock,
                'current_reserved' => $level->reserved,
                'demand_period_days' => 30,
            ],
        ]);

        if (! $suggestion->exists) {
            throw new RuntimeException('Reorder suggestion creation was cancelled.');
        }

        return $suggestion;
    }

    private function inventoryableKey(ReorderStockLevel $level): string
    {
        return $level->inventoryableType . ':' . $level->inventoryableId;
    }

    private function suggestionKey(ReorderStockLevel $level): string
    {
        return $this->inventoryableKey($level) . ':' . $level->locationId;
    }

    /**
     * Calculate Economic Order Quantity (EOQ).
     */
    public function calculateEOQ(
        Model $model,
        int $annualDemand,
        ?InventorySupplierLeadtime $supplier = null,
        int $orderingCostMinor = 5000,
        float $holdingCostPercentage = 0.25
    ): int {
        if ($annualDemand < 0 || $orderingCostMinor < 0 || ! is_finite($holdingCostPercentage) || $holdingCostPercentage < 0) {
            throw new InvalidArgumentException('Demand, ordering cost and holding cost must be finite and non-negative.');
        }

        if ($annualDemand === 0) {
            return $supplier->minimum_order_quantity ?? 1;
        }

        $unitCost = $supplier->unit_cost_minor ?? 1000;
        $holdingCost = $unitCost * $holdingCostPercentage;

        if ($holdingCost <= 0) {
            $holdingCost = 1;
        }

        $eoq = ceil(sqrt((2.0 * $annualDemand * 365 * $orderingCostMinor) / $holdingCost));

        if (! is_finite($eoq) || $eoq >= (float) PHP_INT_MAX) {
            throw new OverflowException('Economic order quantity exceeds the integer range.');
        }

        return max((int) $eoq, $supplier->minimum_order_quantity ?? 1);
    }

    /**
     * Get primary supplier for a model.
     */
    public function getPrimarySupplier(Model $model): ?InventorySupplierLeadtime
    {
        return InventoryOwnerScope::forMutation(
            InventorySupplierLeadtime::query()->forModel($model)->active()
        )->orderByDesc('is_primary')
            ->orderBy('lead_time_days')
            ->orderBy('id')
            ->first();
    }

    /**
     * Get all pending suggestions by urgency.
     *
     * @return Collection<int, InventoryReorderSuggestion>
     */
    public function getPendingSuggestions(): Collection
    {
        $query = InventoryReorderSuggestion::query()
            ->pending()
            ->byUrgency()
            ->with(['inventoryable', 'location', 'supplierLeadtime']);

        $this->applyOwnerScopeToSuggestionQuery($query);

        return $query->get();
    }

    /**
     * Get critical suggestions requiring immediate action.
     *
     * @return Collection<int, InventoryReorderSuggestion>
     */
    public function getCriticalSuggestions(): Collection
    {
        $query = InventoryReorderSuggestion::query()
            ->actionable()
            ->critical()
            ->with(['inventoryable', 'location', 'supplierLeadtime']);

        $this->applyOwnerScopeToSuggestionQuery($query);

        return $query->get();
    }

    /**
     * Approve a suggestion.
     */
    public function approve(InventoryReorderSuggestion $suggestion, ?string $approvedBy = null): bool
    {
        return app(ApproveReorderSuggestion::class)->handle($suggestion, $approvedBy);
    }

    /**
     * Bulk approve suggestions.
     *
     * @param  Collection<int, InventoryReorderSuggestion>  $suggestions
     */
    public function bulkApprove(Collection $suggestions, ?string $approvedBy = null): int
    {
        $approved = 0;

        foreach ($suggestions as $suggestion) {
            if ($this->approve($suggestion, $approvedBy)) {
                $approved++;
            }
        }

        return $approved;
    }

    /**
     * Expire old actionable suggestions.
     */
    public function expireOld(int $daysOld = 14): int
    {
        if ($daysOld < 0) {
            throw new InvalidArgumentException('Reorder suggestion expiry age must be non-negative.');
        }

        $cutoff = CarbonImmutable::now()->subDays($daysOld);

        $oldQuery = InventoryOwnerScope::forMutation(InventoryReorderSuggestion::query())
            ->actionable()
            ->where('created_at', '<', $cutoff);

        $old = $oldQuery->reorder()->lazyById(500);

        $expired = 0;

        foreach ($old as $suggestion) {
            if (app(AdvanceReorderSuggestion::class)->expire($suggestion, $cutoff)) {
                $expired++;
            }
        }

        return $expired;
    }

    /**
     * Get replenishment statistics.
     *
     * @return array{pending: int, approved: int, ordered: int, critical: int, total_value: int}
     */
    public function getStatistics(): array
    {
        $suggestionsQuery = InventoryReorderSuggestion::query()->actionable();
        $this->applyOwnerScopeToSuggestionQuery($suggestionsQuery);

        $counts = (clone $suggestionsQuery)
            ->toBase()
            ->selectRaw('COUNT(*) AS total')
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS pending', [ReorderSuggestionStatus::Pending->value])
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS approved', [ReorderSuggestionStatus::Approved->value])
            ->selectRaw('SUM(CASE WHEN urgency = ? THEN 1 ELSE 0 END) AS critical', [ReorderUrgency::Critical->value])
            ->first();

        $orderedQuery = InventoryReorderSuggestion::query()
            ->where('status', ReorderSuggestionStatus::Ordered);
        $this->applyOwnerScopeToSuggestionQuery($orderedQuery);

        $suggestionTable = (new InventoryReorderSuggestion)->getTable();
        $leadtimeTable = (new InventorySupplierLeadtime)->getTable();

        $totalValue = (clone $suggestionsQuery)
            ->leftJoin($leadtimeTable, $leadtimeTable . '.id', '=', $suggestionTable . '.supplier_leadtime_id')
            ->sum(new IdentifierExpression('(%s * COALESCE(%s, 0))', [
                $suggestionTable . '.suggested_quantity',
                $leadtimeTable . '.unit_cost_minor',
            ]));

        return [
            'pending' => (int) ($counts->pending ?? 0),
            'approved' => (int) ($counts->approved ?? 0),
            'ordered' => $orderedQuery->count(),
            'critical' => (int) ($counts->critical ?? 0),
            'total_value' => (int) $totalValue,
        ];
    }

    /**
     * @param  Builder<InventoryReorderSuggestion>  $query
     */
    private function applyOwnerScopeToSuggestionQuery(Builder $query): void
    {
        InventoryOwnerScope::applyToLocationQuery($query);

        if (InventoryOwnerScope::isEnabled()) {
            $includeNullLocation = InventoryOwnerScope::includeGlobal() || InventoryOwnerScope::resolveOwner() === null;

            if (! $includeNullLocation) {
                $query->whereNotNull('location_id');
            }
        }
    }

    /**
     * Calculate suggested quantity.
     */
    private function calculateSuggestedQuantity(
        ReorderStockLevel $level,
        int $avgDailyDemand,
        int $leadTimeDays,
        ?int $eoq
    ): int {
        $safetyStock = $level->safetyStock ?? 0;
        $maxStock = $level->maxStock ?? ($safetyStock * 4);
        $currentStock = $level->available;

        $orderUpToLevel = $maxStock;

        $needed = $orderUpToLevel - $currentStock;

        $reviewPeriodDemand = $avgDailyDemand * ($leadTimeDays + 7);
        $minOrder = max($reviewPeriodDemand, $eoq ?? 1);

        return max($needed, $minOrder);
    }
}
