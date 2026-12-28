<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Traceability\Queries;

use AIArmada\Inventory\Features\Traceability\Api\BatchAging;
use AIArmada\Inventory\Features\Traceability\Models\InventoryBatch;
use AIArmada\Inventory\Support\InventoryOwnerScope;
use Carbon\CarbonImmutable;

final readonly class BatchAgingQuery implements BatchAging
{
    /** @return list<array{age_range: string, batch_count: int, total_quantity: int, total_value: int, expiring_soon: int}> */
    public function summarize(): array
    {
        $now = CarbonImmutable::now();
        $expiryCutoff = $now->addDays(30);
        $ranges = [
            '0-30 days' => [0, 30],
            '31-60 days' => [31, 60],
            '61-90 days' => [61, 90],
            '91-180 days' => [91, 180],
            '181-365 days' => [181, 365],
            'Over 1 year' => [366, PHP_INT_MAX],
        ];
        $buckets = [];

        foreach (array_keys($ranges) as $label) {
            $buckets[$label] = [
                'age_range' => $label,
                'batch_count' => 0,
                'total_quantity' => 0,
                'total_value' => 0,
                'expiring_soon' => 0,
            ];
        }

        $today = $now->toDateString();

        $caseExpression = implode(' ', [
            'CASE',
            "WHEN (CAST(? AS date) - manufactured_at) <= 30 THEN '0-30 days'",
            "WHEN (CAST(? AS date) - manufactured_at) <= 60 THEN '31-60 days'",
            "WHEN (CAST(? AS date) - manufactured_at) <= 90 THEN '61-90 days'",
            "WHEN (CAST(? AS date) - manufactured_at) <= 180 THEN '91-180 days'",
            "WHEN (CAST(? AS date) - manufactured_at) <= 365 THEN '181-365 days'",
            "ELSE 'Over 1 year' END",
        ]);

        $query = InventoryOwnerScope::applyToLocationQuery(InventoryBatch::query())
            ->whereNotNull('manufactured_at')
            ->where('manufactured_at', '<=', $today);

        $rows = $query->toBase()
            ->selectRaw("{$caseExpression} AS age_range", array_fill(0, 5, $today))
            ->selectRaw('COUNT(*) AS batch_count')
            ->selectRaw('COALESCE(SUM(quantity_on_hand), 0) AS total_quantity')
            ->selectRaw('COALESCE(SUM(quantity_on_hand * COALESCE(unit_cost_minor, 0)), 0) AS total_value')
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN expires_at IS NOT NULL AND expires_at >= ? AND expires_at <= ? THEN 1 ELSE 0 END), 0) AS expiring_soon',
                [$now, $expiryCutoff],
            )
            ->groupByRaw('1')
            ->get();

        foreach ($rows as $row) {
            $label = (string) $row->age_range;

            if (! isset($buckets[$label])) {
                continue;
            }

            $buckets[$label]['batch_count'] = (int) $row->batch_count;
            $buckets[$label]['total_quantity'] = (int) $row->total_quantity;
            $buckets[$label]['total_value'] = (int) $row->total_value;
            $buckets[$label]['expiring_soon'] = (int) $row->expiring_soon;
        }

        return array_values($buckets);
    }
}
