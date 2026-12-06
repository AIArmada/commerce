<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentTestCase;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\FilamentVouchers\Widgets\VoucherWalletStatsWidget;
use AIArmada\Vouchers\Data\VoucherType;
use AIArmada\Vouchers\Features\Lifecycle\Models\Voucher;
use AIArmada\Vouchers\Features\Wallet\Models\VoucherWallet;
use Illuminate\Support\Facades\DB;

uses(FilamentTestCase::class);

it('loads wallet counts and trend with two cached queries', function (): void {
    $user = User::query()->create([
        'name' => 'Wallet Stats User',
        'email' => 'wallet-stats@example.com',
        'password' => 'secret',
    ]);

    $voucher = Voucher::query()->create([
        'code' => 'WALLET-STATS',
        'name' => 'Wallet Stats Voucher',
        'type' => VoucherType::Fixed,
        'value' => 100,
        'currency' => 'USD',
        'status' => 'active',
    ]);

    VoucherWallet::query()->create([
        'voucher_id' => $voucher->id,
        'holder_type' => $user->getMorphClass(),
        'holder_id' => (string) $user->getKey(),
        'claimed_at' => now(),
    ]);

    $widget = app(VoucherWalletStatsWidget::class);
    $method = new ReflectionMethod($widget, 'getStats');

    DB::enableQueryLog();
    DB::flushQueryLog();

    try {
        $stats = $method->invoke($widget);
    } finally {
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
    }

    $walletQueries = array_filter(
        $queries,
        static fn (array $query): bool => str_contains($query['query'], 'voucher_wallets'),
    );

    expect($stats)->toHaveCount(6)
        ->and($walletQueries)->toHaveCount(2);
});
