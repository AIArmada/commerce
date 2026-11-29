<?php

declare(strict_types=1);

namespace AIArmada\FilamentVouchers\Support;

use AIArmada\CommerceSupport\Persistence\OwnerCache;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerQuery;
use AIArmada\Vouchers\Features\Lifecycle\Models\Voucher;
use AIArmada\Vouchers\Features\Lifecycle\Models\VoucherUsage;
use AIArmada\Vouchers\Features\Lifecycle\States\Active;
use AIArmada\Vouchers\Features\Lifecycle\States\Depleted;
use AIArmada\Vouchers\Features\Lifecycle\States\Expired;
use AIArmada\Vouchers\Features\Lifecycle\States\VoucherStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

final class VoucherStatsAggregator
{
    /**
     * @return array{
     *     total: int,
     *     active: int,
     *     upcoming: int,
     *     expired: int,
     *     manual_redemptions: int,
     *     total_discount_minor: int,
     * }
     */
    public function overview(): array
    {
        /** @var array{total: int, active: int, upcoming: int, expired: int, manual_redemptions: int, total_discount_minor: int} $overview */
        $overview = OwnerCache::remember(
            OwnerContext::resolve(),
            'filament-vouchers.stats-overview',
            30,
            function (): array {
                $now = CarbonImmutable::now();
                $voucherQuery = $this->vouchers();
                $voucherTable = $voucherQuery->getModel()->getTable();
                $usageTable = (new VoucherUsage)->getTable();
                $grammar = $voucherQuery->getQuery()->getGrammar();
                $wrappedStatus = $grammar->wrap($voucherTable . '.status');
                $wrappedStartsAt = $grammar->wrap($voucherTable . '.starts_at');
                $wrappedExpiresAt = $grammar->wrap($voucherTable . '.expires_at');
                $wrappedUsageLimit = $grammar->wrap($voucherTable . '.usage_limit');
                $wrappedVoucherId = $grammar->wrap($voucherTable . '.id');
                $wrappedUsageTable = $grammar->wrapTable($usageTable);
                $wrappedUsageVoucherId = $grammar->wrap($usageTable . '.voucher_id');

                $activeStatus = VoucherStatus::normalize(Active::class);
                $expiredStatus = VoucherStatus::normalize(Expired::class);
                $depletedStatus = VoucherStatus::normalize(Depleted::class);

                /** @var object{total: int|string, active: int|string, upcoming: int|string, expired: int|string} $counts */
                $counts = $voucherQuery
                    ->selectRaw(
                        'COUNT(*) as total, ' .
                        "COALESCE(SUM(CASE WHEN {$wrappedStatus} = ? AND ({$wrappedStartsAt} IS NULL OR {$wrappedStartsAt} <= ?) AND ({$wrappedExpiresAt} IS NULL OR {$wrappedExpiresAt} >= ?) AND ({$wrappedUsageLimit} IS NULL OR (SELECT COUNT(*) FROM {$wrappedUsageTable} WHERE {$wrappedUsageVoucherId} = {$wrappedVoucherId}) < {$wrappedUsageLimit}) THEN 1 ELSE 0 END), 0) as active, " .
                        "COALESCE(SUM(CASE WHEN {$wrappedStartsAt} > ? THEN 1 ELSE 0 END), 0) as upcoming, " .
                        "COALESCE(SUM(CASE WHEN {$wrappedStatus} = ? OR ({$wrappedStatus} NOT IN (?, ?) AND {$wrappedExpiresAt} IS NOT NULL AND {$wrappedExpiresAt} <= ?) THEN 1 ELSE 0 END), 0) as expired",
                        [$activeStatus, $now, $now, $now, $expiredStatus, $expiredStatus, $depletedStatus, $now],
                    )
                    ->first();

                /** @var object{manual_redemptions: int|string, total_discount_minor: int|string} $usageCounts */
                $usageCounts = $this->usages()
                    ->selectRaw(
                        'COALESCE(SUM(discount_amount), 0) as total_discount_minor, ' .
                        'COALESCE(SUM(CASE WHEN channel = ? THEN 1 ELSE 0 END), 0) as manual_redemptions',
                        [VoucherUsage::CHANNEL_MANUAL],
                    )
                    ->first();

                return [
                    'total' => (int) $counts->total,
                    'active' => (int) $counts->active,
                    'upcoming' => (int) $counts->upcoming,
                    'expired' => (int) $counts->expired,
                    'manual_redemptions' => (int) $usageCounts->manual_redemptions,
                    'total_discount_minor' => (int) $usageCounts->total_discount_minor,
                ];
            },
        );

        return $overview;
    }

    /**
     * @return Builder<Voucher>
     */
    private function vouchers(): Builder
    {
        /** @var Builder<Voucher> $query */
        $query = Voucher::query();

        /** @var Builder<Voucher> $scoped */
        $scoped = OwnerQuery::applyToEloquentBuilder(
            $query,
            OwnerContext::resolve(),
            (bool) config('vouchers.owner.include_global', false),
        );

        return $scoped;
    }

    /**
     * @return Builder<VoucherUsage>
     */
    private function usages(): Builder
    {
        /** @var Builder<VoucherUsage> $query */
        $query = VoucherUsage::query();

        if (! config('vouchers.owner.enabled', false)) {
            return $query;
        }

        $voucherQuery = Voucher::query()->select('id');

        $voucherQuery = OwnerQuery::applyToEloquentBuilder(
            $voucherQuery,
            OwnerContext::resolve(),
            (bool) config('vouchers.owner.include_global', false),
        );

        return $query->whereIn('voucher_id', $voucherQuery);
    }

    /**
     * Delegate per-voucher reporting to the domain model so applied,
     * redeemed, abandoned, and conversion definitions cannot drift.
     *
     * @return array<string, mixed>
     */
    public function statistics(Voucher $voucher): array
    {
        return $voucher->getStatistics();
    }
}
