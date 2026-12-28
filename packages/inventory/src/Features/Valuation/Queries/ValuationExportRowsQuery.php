<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Valuation\Queries;

use AIArmada\Inventory\Features\Valuation\Api\ValuationExportRows;
use AIArmada\Inventory\Features\Valuation\Models\InventoryValuationSnapshot;
use AIArmada\Inventory\Support\InventoryOwnerScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

final readonly class ValuationExportRowsQuery implements ValuationExportRows
{
    public function rows(CarbonImmutable $startDate, CarbonImmutable $endDate): iterable
    {
        $query = InventoryOwnerScope::applyToLocationQuery(
            InventoryValuationSnapshot::query()
                ->with('location:id,name')
                ->whereDate('snapshot_date', '>=', $startDate->toDateString())
                ->whereDate('snapshot_date', '<=', $endDate->toDateString())
                ->orderBy('snapshot_date', 'desc')
        );

        if (InventoryOwnerScope::isEnabled()) {
            $query->where(function (Builder $snapshots): void {
                $snapshots->whereNull('location_id')
                    ->orWhereHas('location', fn (Builder $location): Builder => InventoryOwnerScope::applyToLocationQuery($location));
            });
        }

        $lastDate = null;
        $lastId = null;

        while (true) {
            $page = (clone $query);

            if ($lastId !== null) {
                $page->where(function (Builder $filter) use ($lastDate, $lastId): void {
                    $filter->where('snapshot_date', '<', $lastDate)
                        ->orWhere(function (Builder $tie) use ($lastDate, $lastId): void {
                            $tie->where('snapshot_date', '=', $lastDate)
                                ->where('id', '>', $lastId);
                        });
                });
            }

            /** @var Collection<int, InventoryValuationSnapshot> $batch */
            $batch = $page
                ->orderBy('snapshot_date', 'desc')
                ->orderBy('id')
                ->limit(500)
                ->get();

            foreach ($batch as $snapshot) {
                yield [
                    $snapshot->snapshot_date->format('Y-m-d'),
                    $snapshot->costing_method->label(),
                    $snapshot->location_id === null ? 'All Locations' : ($snapshot->location->name ?? 'Unknown'),
                    $snapshot->sku_count,
                    $snapshot->total_quantity,
                    $snapshot->total_value_minor / 100,
                    $snapshot->average_unit_cost_minor / 100,
                    $snapshot->currency,
                    $snapshot->variance_from_previous_minor !== null ? $snapshot->variance_from_previous_minor / 100 : null,
                    $snapshot->created_at?->format('Y-m-d H:i:s'),
                ];
            }

            if ($batch->count() < 500) {
                return;
            }

            $last = $batch->last();

            if (! $last instanceof InventoryValuationSnapshot) {
                return;
            }

            $lastDate = $last->snapshot_date->toDateString();
            $lastId = $last->id;
        }
    }
}
