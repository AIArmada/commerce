<?php

declare(strict_types=1);

namespace AIArmada\FilamentVouchers\Widgets;

use AIArmada\CommerceSupport\Persistence\OwnerCache;
use AIArmada\CommerceSupport\Support\ConnectionDriver;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerQuery;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\FilamentVouchers\Resources\VoucherWalletResource;
use AIArmada\Vouchers\Features\Lifecycle\Models\Voucher;
use AIArmada\Vouchers\Features\Wallet\Models\VoucherWallet;
use Carbon\CarbonImmutable;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;

final class VoucherWalletStatsWidget extends BaseWidget
{
    public static function canView(): bool
    {
        return VoucherWalletResource::canViewAny();
    }

    protected function getStats(): array
    {
        /** @var array{total: int, claimed: int, redeemed: int, available: int, unique_vouchers: int, unique_holders: int, trend: array<int, int>} $counts */
        $counts = OwnerCache::remember(
            OwnerContext::resolve(),
            'filament-vouchers.wallet-stats',
            30,
            function (): array {
                $wallets = $this->wallets();
                $concat = $this->holderConcatExpression($wallets);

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
                    'trend' => $this->getWalletTrend($wallets),
                ];
            },
        );

        $total = $counts['total'];
        $claimed = $counts['claimed'];
        $redeemed = $counts['redeemed'];
        $available = $counts['available'];

        // Calculate unique vouchers in wallets
        $uniqueVouchers = $counts['unique_vouchers'];

        // Calculate unique holders (users/stores/teams) who have vouchers in their wallets
        $uniqueOwners = $counts['unique_holders'];

        return [
            Stat::make('Total Wallet Entries', $total)
                ->description('Vouchers saved to wallets')
                ->descriptionIcon(Heroicon::Ticket)
                ->color('primary')
                ->chart($counts['trend']),

            Stat::make('Unique Vouchers', $uniqueVouchers)
                ->description('Different vouchers in wallets')
                ->descriptionIcon(Heroicon::Sparkles)
                ->color('info'),

            Stat::make('Unique Holders', $uniqueOwners)
                ->description('Users with saved vouchers')
                ->descriptionIcon(Heroicon::UserGroup)
                ->color('success'),

            Stat::make('Available', $available)
                ->description('Ready to be used')
                ->descriptionIcon(Heroicon::CheckCircle)
                ->color('success'),

            Stat::make('Claimed', $claimed)
                ->description('Claimed by owners')
                ->descriptionIcon(Heroicon::ShieldCheck)
                ->color('warning'),

            Stat::make('Redeemed', $redeemed)
                ->description('Already used')
                ->descriptionIcon(Heroicon::CheckBadge)
                ->color('danger'),
        ];
    }

    protected function getColumns(): int
    {
        return 3;
    }

    /**
     * Get wallet entries trend for the last 7 days.
     *
     * @return array<int, int>
     */
    private function getWalletTrend(Builder $wallets): array
    {
        $now = CarbonImmutable::now();
        $startDate = $now->copy()->subDays(6)->startOfDay();

        /** @var Connection $connection */
        $connection = $wallets->getConnection();
        $driver = ConnectionDriver::name($connection);
        $dateExpression = match ($driver) {
            'sqlite' => 'date(created_at)',
            default => 'DATE(created_at)',
        };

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

    /** @return literal-string */
    private function holderConcatExpression(Builder $wallets): string
    {
        $driver = ConnectionDriver::name($wallets->getConnection());

        return $driver === 'pgsql' || $driver === 'sqlite'
            ? "holder_type || '-' || holder_id"
            : "CONCAT(holder_type, '-', holder_id)";
    }

    /**
     * @return Builder<VoucherWallet>
     */
    private function wallets(): Builder
    {
        /** @var Builder<VoucherWallet> $query */
        $query = VoucherWallet::query();

        if (! OwnerScopeConfigFactory::fromConfig('vouchers.owner')->enabled) {
            return $query;
        }

        $voucherQuery = Voucher::query()->select('id');

        $voucherQuery = OwnerQuery::applyToEloquentBuilder(
            $voucherQuery,
            OwnerContext::resolve(),
            OwnerScopeConfigFactory::fromConfig('vouchers.owner')->includeGlobal,
        );

        return $query->forOwner(includeGlobal: false)->whereIn('voucher_id', $voucherQuery);
    }
}
