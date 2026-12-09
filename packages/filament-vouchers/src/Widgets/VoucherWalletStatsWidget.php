<?php

declare(strict_types=1);

namespace AIArmada\FilamentVouchers\Widgets;

use AIArmada\CommerceSupport\Persistence\OwnerCache;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\FilamentVouchers\Resources\VoucherWalletResource;
use AIArmada\Vouchers\Features\Wallet\Api\WalletApi;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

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
            static fn (): array => app(WalletApi::class)->walletOverviewStatistics(),
        );

        $total = $counts['total'];
        $claimed = $counts['claimed'];
        $redeemed = $counts['redeemed'];
        $available = $counts['available'];

        $uniqueVouchers = $counts['unique_vouchers'];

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
}
