<?php

declare(strict_types=1);

namespace AIArmada\Vouchers\Features\Wallet\Queries;

use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Vouchers\Features\Lifecycle\Api\LifecycleApi;
use AIArmada\Vouchers\Features\Wallet\Api\WalletApi;
use AIArmada\Vouchers\Features\Wallet\Models\VoucherWallet;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

final readonly class EloquentWalletApi implements WalletApi
{
    public function __construct(
        private LifecycleApi $lifecycle,
    ) {}

    public function walletModelClass(): string
    {
        return VoucherWallet::class;
    }

    public function walletOverviewStatistics(): array
    {
        $wallets = $this->wallets();
        $concat = "holder_type || '-' || holder_id";

        /** @var object{total: int|string, claimed: int|string, redeemed: int|string, available: int|string, unique_vouchers: int|string, unique_holders: int|string} $counts */
        $counts = (clone $wallets)
            ->selectRaw(
                'COUNT(*) as total, ' .
                'COALESCE(SUM(CASE WHEN claimed_at IS NOT NULL THEN 1 ELSE 0 END), 0) as claimed, ' .
                'COALESCE(SUM(CASE WHEN redeemed_at IS NOT NULL THEN 1 ELSE 0 END), 0) as redeemed, ' .
                'COALESCE(SUM(CASE WHEN claimed_at IS NOT NULL AND redeemed_at IS NULL THEN 1 ELSE 0 END), 0) as available, ' .
                'COUNT(DISTINCT voucher_id) as unique_vouchers, ' .
                "COUNT(DISTINCT {$concat}) as unique_holders",
            )
            ->first();

        return [
            'total' => (int) $counts->total,
            'claimed' => (int) $counts->claimed,
            'redeemed' => (int) $counts->redeemed,
            'available' => (int) $counts->available,
            'unique_vouchers' => (int) $counts->unique_vouchers,
            'unique_holders' => (int) $counts->unique_holders,
            'trend' => $this->walletTrend($wallets),
        ];
    }

    /** @return Builder<VoucherWallet> */
    private function wallets(): Builder
    {
        /** @var Builder<VoucherWallet> $query */
        $query = VoucherWallet::query();

        if (! OwnerScopeConfigFactory::fromConfig('vouchers.owner')->enabled) {
            return $query;
        }

        return $query->forOwner(includeGlobal: false)
            ->whereIn('voucher_id', $this->lifecycle->visibleVoucherIds());
    }

    /**
     * @param  Builder<VoucherWallet>  $wallets
     * @return array<int, int>
     */
    private function walletTrend(Builder $wallets): array
    {
        $now = CarbonImmutable::now();
        $startDate = $now->copy()->subDays(6)->startOfDay();

        $dateExpression = 'DATE(created_at)';

        /** @var array<string, int> $countsByDate */
        $countsByDate = (clone $wallets)
            ->selectRaw("{$dateExpression} as date, COUNT(*) as count")
            ->where('created_at', '>=', $startDate)
            ->groupByRaw($dateExpression)
            ->pluck('count', 'date')
            ->map(static fn (mixed $count): int => (int) $count)
            ->all();

        $data = [];

        for ($i = 6; $i >= 0; $i--) {
            $date = $now->copy()->subDays($i)->format('Y-m-d');
            $data[] = $countsByDate[$date] ?? 0;
        }

        return $data;
    }
}
