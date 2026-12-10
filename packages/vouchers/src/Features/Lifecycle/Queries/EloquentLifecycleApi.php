<?php

declare(strict_types=1);

namespace AIArmada\Vouchers\Features\Lifecycle\Queries;

use AIArmada\CommerceSupport\Support\IdentifierExpression;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerQuery;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerScopeOverride;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Vouchers\Data\VoucherData;
use AIArmada\Vouchers\Data\VoucherUsageData;
use AIArmada\Vouchers\Features\Lifecycle\Api\LifecycleApi;
use AIArmada\Vouchers\Features\Lifecycle\Models\Voucher;
use AIArmada\Vouchers\Features\Lifecycle\Models\VoucherUsage;
use AIArmada\Vouchers\Features\Lifecycle\States\Active;
use AIArmada\Vouchers\Features\Lifecycle\States\Depleted;
use AIArmada\Vouchers\Features\Lifecycle\States\Expired;
use AIArmada\Vouchers\Features\Lifecycle\States\Paused;
use AIArmada\Vouchers\Features\Lifecycle\States\VoucherStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

final class EloquentLifecycleApi implements LifecycleApi
{
    public function voucherModelClass(): string
    {
        return Voucher::class;
    }

    public function voucherUsageModelClass(): string
    {
        return VoucherUsage::class;
    }

    public function voucherStatusOptions(): array
    {
        return VoucherStatus::options();
    }

    public function activeVoucherStatus(): string
    {
        return VoucherStatus::normalize(Active::class);
    }

    public function expiredVoucherStatus(): string
    {
        return VoucherStatus::normalize(Expired::class);
    }

    public function depletedVoucherStatus(): string
    {
        return VoucherStatus::normalize(Depleted::class);
    }

    public function voucherStatusLabel(string $status): string
    {
        return VoucherStatus::labelFor($status);
    }

    public function voucherStatusKey(string $status): string
    {
        return match (VoucherStatus::resolveStateClassFor($status)) {
            Active::class => 'active',
            Paused::class => 'paused',
            Expired::class => 'expired',
            Depleted::class => 'depleted',
            default => 'unknown',
        };
    }

    public function canActivateVoucher(string $voucherId): bool
    {
        $voucher = Voucher::query()->find($voucherId);

        return $voucher !== null && $voucher->status instanceof Paused && ! $voucher->isExpired();
    }

    public function canPauseVoucher(string $voucherId): bool
    {
        $voucher = Voucher::query()->find($voucherId);

        return $voucher !== null && $voucher->status instanceof Active && ! $voucher->isExpired();
    }

    public function voucherVisibleToCurrentOwner(string $voucherId): bool
    {
        if (! OwnerScopeConfigFactory::fromConfig('vouchers.owner')->enabled) {
            return true;
        }

        return $this->ownerScopedVoucherQuery()
            ->whereKey($voucherId)
            ->exists();
    }

    public function manualRedemptionVoucher(string $voucherId): ?VoucherData
    {
        $voucher = OwnerScopeConfigFactory::forModelClass(Voucher::class)->enabled
            ? OwnerWriteGuard::findOrFailForOwner(Voucher::class, $voucherId)
            : Voucher::query()->whereKey($voucherId)->first();

        if (! $voucher instanceof Voucher || ! $voucher->allowsManualRedemption() || ! $voucher->hasUsageLimitRemaining()) {
            return null;
        }

        return VoucherSnapshot::fromModel($voucher);
    }

    public function voucherStatistics(string $voucherId): array
    {
        $voucher = Voucher::query()->findOrFail($voucherId);

        return $voucher->getStatistics();
    }

    public function overviewStatistics(): array
    {
        $now = CarbonImmutable::now();
        $voucherQuery = $this->statisticsVouchers();
        $voucherTable = $voucherQuery->getModel()->getTable();
        $live = $voucherQuery->getModel()->livePredicate($voucherQuery, $now);

        $expiredStatus = VoucherStatus::normalize(Expired::class);
        $depletedStatus = VoucherStatus::normalize(Depleted::class);

        /** @var object{total: int|string, active: int|string, upcoming: int|string, expired: int|string} $counts */
        $counts = $voucherQuery
            ->addSelect(new IdentifierExpression(
                'COUNT(*) as total, COALESCE(SUM(CASE WHEN %1$s THEN 1 ELSE 0 END), 0) as active, COALESCE(SUM(CASE WHEN %2$s > ? THEN 1 ELSE 0 END), 0) as upcoming, COALESCE(SUM(CASE WHEN %3$s = ? OR (%3$s NOT IN (?, ?) AND %4$s IS NOT NULL AND %4$s <= ?) THEN 1 ELSE 0 END), 0) as expired',
                [$live['sql'], $voucherTable . '.starts_at', $voucherTable . '.status', $voucherTable . '.expires_at'],
            ))
            ->addBinding([...$live['bindings'], $now, $expiredStatus, $expiredStatus, $depletedStatus, $now], 'select')
            ->first();

        /** @var object{manual_redemptions: int|string, total_discount_minor: int|string} $usageCounts */
        $usageCounts = $this->statisticsUsages()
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
    }

    public function visibleVoucherIds(): array
    {
        if (! OwnerScopeConfigFactory::fromConfig('vouchers.owner')->enabled) {
            return array_values(Voucher::query()
                ->pluck('id')
                ->map(static fn (mixed $id): string => (string) $id)
                ->all());
        }

        return array_values($this->ownerScopedVoucherQuery()
            ->pluck('id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all());
    }

    public function usageCount(string $voucherId): int
    {
        return VoucherUsage::query()
            ->where('voucher_id', $voucherId)
            ->count();
    }

    public function dailyRedemptionCounts(CarbonImmutable $start, CarbonImmutable $end): array
    {
        $usageQuery = VoucherUsage::query();

        if (OwnerScopeConfigFactory::fromConfig('vouchers.owner')->enabled) {
            $usageQuery->whereIn('voucher_id', $this->ownerScopedVoucherIdQuery());
        }

        /** @var list<object{date: string, count: int|string}> $rows */
        $rows = $usageQuery
            ->selectRaw('DATE(used_at) as date, COUNT(*) as count')
            ->where('used_at', '>=', $start)
            ->where('used_at', '<=', $end)
            ->groupByRaw('DATE(used_at)')
            ->orderBy('date')
            ->get()
            ->all();

        $counts = [];

        foreach ($rows as $row) {
            $counts[(string) $row->date] = (int) $row->count;
        }

        return $counts;
    }

    public function usageSummary(string $voucherId): array
    {
        $base = VoucherUsage::query()->where('voucher_id', $voucherId);

        $currency = (clone $base)->latest('used_at')->value('currency');

        if (! is_string($currency) || $currency === '') {
            $currency = Voucher::query()
                ->whereKey($voucherId)
                ->value('currency') ?? (string) config('vouchers.default_currency', 'MYR');
        }

        return [
            'total_redemptions' => (clone $base)->count(),
            'total_savings_minor' => (int) (clone $base)->sum('discount_amount'),
            'currency' => (string) $currency,
            'unique_customers' => $this->distinctRedeemerCount(clone $base),
        ];
    }

    /** @return list<VoucherUsageData> */
    public function usageTimeline(string $voucherId, int $limit): array
    {
        return array_values(VoucherUsage::query()
            ->where('voucher_id', $voucherId)
            ->with(['voucher', 'redeemedBy'])
            ->orderBy('used_at', 'desc')
            ->limit($limit)
            ->get()
            ->map(static fn (VoucherUsage $usage): VoucherUsageData => VoucherUsageSnapshot::fromModel($usage))
            ->all());
    }

    public function usageData(string $usageId): ?VoucherUsageData
    {
        $usage = VoucherUsage::query()
            ->with(['voucher', 'redeemedBy'])
            ->find($usageId);

        return $usage === null ? null : VoucherUsageSnapshot::fromModel($usage);
    }

    public function suggestionCandidates(string $currency, int $limit = 50): array
    {
        $vouchers = $this->suggestionQuery()
            ->withCount('usages')
            ->live()
            ->where('currency', $currency)
            ->orderByDesc('updated_at')
            ->limit($limit)
            ->get();

        return array_values($vouchers
            ->map(static fn (Voucher $voucher): VoucherData => VoucherSnapshot::fromModel($voucher))
            ->all());
    }

    public function resolveSuggestionVoucher(string $voucherId): ?VoucherData
    {
        $voucher = $this->suggestionQuery()
            ->whereKey($voucherId)
            ->first();

        return $voucher === null ? null : VoucherSnapshot::fromModel($voucher);
    }

    public function remainingUses(string $voucherId): ?int
    {
        $voucher = Voucher::query()->find($voucherId);

        return $voucher?->getRemainingUses();
    }

    /** @param Builder<VoucherUsage> $query */
    private function distinctRedeemerCount(Builder $query): int
    {
        return (int) $query
            ->whereNotNull('redeemed_by_type')
            ->whereNotNull('redeemed_by_id')
            ->selectRaw('COUNT(DISTINCT (redeemed_by_type, redeemed_by_id)) as aggregate')
            ->value('aggregate');
    }

    /** @return Builder<Voucher> */
    private function suggestionQuery(): Builder
    {
        $query = Voucher::query();

        if (! OwnerScopeConfigFactory::fromConfig('vouchers.owner')->enabled) {
            return $query;
        }

        $scope = Voucher::ownerScopeConfig();
        $owner = OwnerContext::resolveConfigured($scope);
        OwnerContext::assertResolvedOrExplicitGlobal($owner);

        return $query->forOwner($owner, $scope->includeGlobal && ! OwnerScopeOverride::suppressIncludeGlobal());
    }

    /** @return Builder<Voucher> */
    private function statisticsVouchers(): Builder
    {
        /** @var Builder<Voucher> $query */
        $query = Voucher::query();

        /** @var Builder<Voucher> $scoped */
        $scoped = OwnerQuery::applyToEloquentBuilder(
            $query,
            OwnerContext::resolve(),
            OwnerScopeConfigFactory::fromConfig('vouchers.owner')->includeGlobal,
        );

        return $scoped;
    }

    /** @return Builder<VoucherUsage> */
    private function statisticsUsages(): Builder
    {
        /** @var Builder<VoucherUsage> $query */
        $query = VoucherUsage::query();

        if (! OwnerScopeConfigFactory::fromConfig('vouchers.owner')->enabled) {
            return $query;
        }

        return $query->whereIn('voucher_id', $this->ownerScopedVoucherIdQuery());
    }

    /** @return Builder<Voucher> */
    private function ownerScopedVoucherQuery(): Builder
    {
        /** @var Builder<Voucher> $query */
        $query = Voucher::query();

        /** @var Builder<Voucher> $scoped */
        $scoped = OwnerQuery::applyToEloquentBuilder(
            $query,
            OwnerContext::resolve(),
            OwnerScopeConfigFactory::fromConfig('vouchers.owner')->includeGlobal,
        );

        return $scoped;
    }

    /** @return Builder<Voucher> */
    private function ownerScopedVoucherIdQuery(): Builder
    {
        /** @var Builder<Voucher> $query */
        $query = Voucher::query()->select('id');

        /** @var Builder<Voucher> $scoped */
        $scoped = OwnerQuery::applyToEloquentBuilder(
            $query,
            OwnerContext::resolve(),
            OwnerScopeConfigFactory::fromConfig('vouchers.owner')->includeGlobal,
        );

        return $scoped;
    }
}
