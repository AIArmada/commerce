<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Traceability\Queries;

use AIArmada\Inventory\Features\Traceability\Models\InventoryBatch;
use AIArmada\Inventory\Support\InventoryOwnerScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

final class ExpiryMonitorService
{
    /**
     * Get batches expiring within days.
     *
     * @return Collection<int, InventoryBatch>
     */
    public function getExpiringBatches(int $days = 30): Collection
    {
        return InventoryOwnerScope::applyToLocationQuery(
            InventoryBatch::query()
                ->active()
                ->expiringSoon($days)
                ->with(['location', 'inventoryable'])
                ->orderBy('expires_at')
        )->get();
    }

    /**
     * Get expiry summary grouped by expiry date.
     *
     * @return array<string, array{count: int, total_quantity: int, batches: Collection<int, InventoryBatch>}>
     */
    public function getExpirySummaryByDate(int $days = 90): array
    {
        $query = InventoryOwnerScope::applyToLocationQuery(
            InventoryBatch::query()
                ->active()
                ->whereNotNull('expires_at')
                ->whereBetween('expires_at', [CarbonImmutable::now(), CarbonImmutable::now()->addDays($days)])
                ->orderBy('expires_at')
        );

        $batches = $query->get();

        $summary = [];

        foreach ($batches as $batch) {
            $date = $batch->expires_at?->toDateString() ?? 'unknown';

            if (! isset($summary[$date])) {
                $summary[$date] = [
                    'count' => 0,
                    'total_quantity' => 0,
                    'batches' => new Collection,
                ];
            }

            $summary[$date]['count']++;
            $summary[$date]['total_quantity'] += $batch->quantity_on_hand;
            $summary[$date]['batches']->push($batch);
        }

        return $summary;
    }

    /**
     * Get expiry risk assessment.
     *
     * @return array{
     *     critical: Collection<int, InventoryBatch>,
     *     warning: Collection<int, InventoryBatch>,
     *     attention: Collection<int, InventoryBatch>,
     *     total_at_risk_value: int
     * }
     */
    public function getExpiryRiskAssessment(): array
    {
        $now = CarbonImmutable::now();
        $critical = $this->expiryWindow($now, $now->addDays(7), true);
        $warning = $this->expiryWindow($now->addDays(7), $now->addDays(30));
        $attention = $this->expiryWindow($now->addDays(30), $now->addDays(90));

        $totalAtRisk = $critical->merge($warning)->sum(function (InventoryBatch $batch): int {
            return $batch->quantity_on_hand * ($batch->unit_cost_minor ?? 0);
        });

        return [
            'critical' => $critical,
            'warning' => $warning,
            'attention' => $attention,
            'total_at_risk_value' => $totalAtRisk,
        ];
    }

    /**
     * Get batches that will expire before they can be sold (based on sales velocity).
     *
     * @return Collection<int, InventoryBatch>
     */
    public function getSlowMovingExpiringBatches(int $averageDailySales = 1): Collection
    {
        $now = CarbonImmutable::now();

        $query = InventoryOwnerScope::applyToLocationQuery(
            InventoryBatch::query()
                ->active()
                ->whereNotNull('expires_at')
                ->where('expires_at', '>', $now)
        );

        return $query
            ->whereRaw(
                'quantity_on_hand > FLOOR(EXTRACT(EPOCH FROM (expires_at - CAST(? AS timestamptz))) / 86400) * ?',
                [$now, $averageDailySales],
            )
            ->get();
    }

    /**
     * Get disposal candidates (expired or near-expired with no value).
     *
     * @return Collection<int, InventoryBatch>
     */
    public function getDisposalCandidates(): Collection
    {
        return $this->disposalCandidatesQuery()->get();
    }

    /**
     * Calculate potential write-off value.
     *
     * @return array{count: int, total_quantity: int, total_value_minor: int}
     */
    public function calculateWriteOffValue(): array
    {
        $row = $this->disposalCandidatesQuery()
            ->toBase()
            ->selectRaw('COUNT(*) AS candidate_count')
            ->selectRaw('COALESCE(SUM(quantity_on_hand), 0) AS total_quantity')
            ->selectRaw('COALESCE(SUM(quantity_on_hand * COALESCE(unit_cost_minor, 0)), 0) AS total_value_minor')
            ->first();

        return [
            'count' => (int) ($row->candidate_count ?? 0),
            'total_quantity' => (int) ($row->total_quantity ?? 0),
            'total_value_minor' => (int) ($row->total_value_minor ?? 0),
        ];
    }

    /** @return Builder<InventoryBatch> */
    private function disposalCandidatesQuery(): Builder
    {
        return InventoryOwnerScope::applyToLocationQuery(
            InventoryBatch::query()
                ->where(function (Builder $query): void {
                    $query->expired()
                        ->orWhere(function (Builder $nearExpiry): void {
                            $nearExpiry->expiringSoon(3)
                                ->where('quantity_on_hand', '>', 0);
                        });
                })
                ->where('quantity_reserved', 0)
        );
    }

    /**
     * Generate expiry alert notifications.
     *
     * @return array<array{batch_id: string, batch_number: string, days_until_expiry: int|null, quantity: int, severity: string}>
     */
    public function generateExpiryAlerts(): array
    {
        $alerts = [];

        $now = CarbonImmutable::now();
        $critical = $this->expiryWindow($now, $now->addDays(7), true);
        $warning = $this->expiryWindow($now->addDays(7), $now->addDays(30));

        foreach ($critical as $batch) {
            $alerts[] = [
                'batch_id' => $batch->id,
                'batch_number' => $batch->batch_number,
                'days_until_expiry' => $batch->days_until_expiry,
                'quantity' => $batch->quantity_on_hand,
                'severity' => 'critical',
            ];
        }

        foreach ($warning as $batch) {
            $alerts[] = [
                'batch_id' => $batch->id,
                'batch_number' => $batch->batch_number,
                'days_until_expiry' => $batch->days_until_expiry,
                'quantity' => $batch->quantity_on_hand,
                'severity' => 'warning',
            ];
        }

        return $alerts;
    }

    /** @return Collection<int, InventoryBatch> */
    private function expiryWindow(CarbonImmutable $start, CarbonImmutable $end, bool $includeStart = false): Collection
    {
        return InventoryOwnerScope::applyToLocationQuery(InventoryBatch::query())
            ->active()
            ->where('expires_at', $includeStart ? '>=' : '>', $start)
            ->where('expires_at', '<=', $end)
            ->orderBy('expires_at')
            ->orderBy('id')
            ->get();
    }
}
