<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentTestCase;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\FilamentVouchers\Support\VoucherStatsAggregator;
use AIArmada\Vouchers\Data\VoucherType;
use AIArmada\Vouchers\Features\Lifecycle\Api\LifecycleApi;
use AIArmada\Vouchers\Features\Lifecycle\Models\Voucher;
use AIArmada\Vouchers\Features\Lifecycle\Models\VoucherUsage;
use Illuminate\Support\Facades\DB;

uses(FilamentTestCase::class);

beforeEach(function (): void {
    $active = OwnerContext::withOwner(null, static fn (): Voucher => Voucher::create([
        'code' => 'ACTIVE-10',
        'name' => 'Active Voucher',
        'type' => VoucherType::Fixed,
        'value' => 1000,
        'currency' => 'USD',
        'status' => 'active',
        'allows_manual_redemption' => true,
        'starts_at' => now()->subDay(),
    ]));

    OwnerContext::withOwner(null, static fn (): Voucher => Voucher::create([
        'code' => 'UPCOMING-15',
        'name' => 'Upcoming Voucher',
        'type' => VoucherType::Percentage,
        'value' => 1500,
        'currency' => 'USD',
        'status' => 'active',
        'allows_manual_redemption' => true,
        'starts_at' => now()->addDay(),
    ]));

    OwnerContext::withOwner(null, static fn (): Voucher => Voucher::create([
        'code' => 'EXPIRED-5',
        'name' => 'Expired Voucher',
        'type' => VoucherType::Fixed,
        'value' => 500,
        'currency' => 'USD',
        'status' => 'expired',
        'allows_manual_redemption' => false,
        'expires_at' => now()->subDay(),
    ]));

    VoucherUsage::create([
        'voucher_id' => $active->id,
        'discount_amount' => 2500,
        'currency' => 'USD',
        'channel' => VoucherUsage::CHANNEL_MANUAL,
        'used_at' => now()->subMinutes(10),
    ]);

    VoucherUsage::create([
        'voucher_id' => $active->id,
        'discount_amount' => 500,
        'currency' => 'USD',
        'channel' => VoucherUsage::CHANNEL_API,
        'used_at' => now()->subMinutes(5),
    ]);
});

it('aggregates voucher overview metrics in two queries', function (): void {
    $aggregator = app(VoucherStatsAggregator::class);

    DB::enableQueryLog();
    DB::flushQueryLog();

    try {
        $stats = OwnerContext::withOwner(null, static fn () => $aggregator->overview());
    } finally {
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
    }

    expect($queries)->toHaveCount(2);

    expect($stats['total'])->toBe(3);
    expect($stats['active'])->toBe(1);
    expect($stats['upcoming'])->toBe(1);
    expect($stats['expired'])->toBe(1);
    expect($stats['manual_redemptions'])->toBe(1);
    expect($stats['total_discount_minor'])->toBe(3000);
});

it('excludes an exhausted voucher from the live count without changing the usage totals', function (): void {
    OwnerContext::withOwner(null, function (): void {
        Voucher::query()->where('code', 'ACTIVE-10')->sole()->update(['usage_limit' => 2]);

        $stats = app(LifecycleApi::class)->overviewStatistics();

        expect($stats['total'])->toBe(3)
            ->and($stats['active'])->toBe(0)
            ->and($stats['upcoming'])->toBe(1)
            ->and($stats['expired'])->toBe(1)
            ->and($stats['manual_redemptions'])->toBe(1)
            ->and($stats['total_discount_minor'])->toBe(3000);
    });
});

it('delegates per-voucher statistics to the domain model', function (): void {
    $aggregator = app(VoucherStatsAggregator::class);

    $voucher = OwnerContext::withOwner(null, static fn (): Voucher => Voucher::query()
        ->where('code', 'ACTIVE-10')
        ->firstOrFail());

    $aggregated = OwnerContext::withOwner(null, static fn () => $aggregator->statistics($voucher));

    expect($aggregated)->toBe($voucher->getStatistics());
});
