<?php

declare(strict_types=1);

use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Reporting\Api\DailyStatsReader;
use AIArmada\Affiliates\Features\Reporting\Api\DailyStatsWriter;
use AIArmada\Affiliates\Features\Reporting\Models\AffiliateDailyStat;
use AIArmada\Affiliates\States\Active;
use AIArmada\CommerceSupport\Settings\ExchangeRateSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;

beforeEach(function (): void {
    Artisan::call('settings:clear-cache');
});

function historicalRatesAffiliate(): Affiliate
{
    return Affiliate::create([
        'code' => 'HIST001',
        'name' => 'Historical Rates Test',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'USD',
    ]);
}

function historicalRatesConfig(): void
{
    (new ExchangeRateSettings([
        'base' => 'USD',
        'rates' => ['MYR' => 5.0, 'EUR' => 1.0],
        'history' => ['2026-01-01' => ['MYR' => 4.0, 'EUR' => 0.8]],
    ]))->save();
}

test('recorded conversions stamp the rate effective at occurred_at', function (): void {
    historicalRatesConfig();
    $affiliate = historicalRatesAffiliate();

    $conversion = AffiliateConversion::create([
        'affiliate_id' => $affiliate->id,
        'affiliate_code' => $affiliate->code,
        'order_reference' => 'ORD-HIST-001',
        'value_minor' => 4000,
        'commission_minor' => 400,
        'commission_currency' => 'MYR',
        'status' => ApprovedConversion::class,
        'occurred_at' => CarbonImmutable::parse('2026-02-01 12:00:00'),
    ]);

    expect($conversion->commission_rate_base)->toBe('USD')
        ->and($conversion->commission_rate_to_base)->toBe('0.25000000');
});

test('baseCommissionMinor prefers the stored rate over live rates', function (): void {
    historicalRatesConfig();
    $affiliate = historicalRatesAffiliate();

    $conversion = AffiliateConversion::create([
        'affiliate_id' => $affiliate->id,
        'affiliate_code' => $affiliate->code,
        'order_reference' => 'ORD-HIST-002',
        'value_minor' => 4000,
        'commission_minor' => 400,
        'commission_currency' => 'MYR',
        'commission_rate_to_base' => '0.25000000',
        'commission_rate_base' => 'USD',
        'status' => ApprovedConversion::class,
        'occurred_at' => CarbonImmutable::parse('2026-02-01 12:00:00'),
    ]);

    expect($conversion->fresh()?->baseCommissionMinor())->toBe(100);
});

test('aggregated period stats use period-end rates, not current rates', function (): void {
    historicalRatesConfig();
    $affiliate = historicalRatesAffiliate();
    $day = CarbonImmutable::parse('2026-02-01');

    AffiliateConversion::create([
        'affiliate_id' => $affiliate->id,
        'affiliate_code' => $affiliate->code,
        'order_reference' => 'ORD-HIST-003',
        'value_minor' => 4000,
        'commission_minor' => 400,
        'commission_currency' => 'MYR',
        'status' => ApprovedConversion::class,
        'occurred_at' => $day->setTime(10, 0),
    ]);

    AffiliateConversion::create([
        'affiliate_id' => $affiliate->id,
        'affiliate_code' => $affiliate->code,
        'order_reference' => 'ORD-HIST-004',
        'value_minor' => 800,
        'commission_minor' => 80,
        'commission_currency' => 'EUR',
        'status' => ApprovedConversion::class,
        'occurred_at' => $day->setTime(11, 0),
    ]);

    app(DailyStatsWriter::class)->aggregateForAffiliate((string) $affiliate->getKey(), $day);

    $stats = app(DailyStatsReader::class)->getAggregatedStats((string) $affiliate->getKey(), $day, $day);

    expect($stats['converted'])->toBeTrue()
        ->and($stats['revenue_cents'])->toBe(2000)
        ->and($stats['commission_cents'])->toBe(200);
});

test('stored commission valuation respects source and target minor-unit precision', function (): void {
    $conversion = new AffiliateConversion([
        'commission_minor' => 1500,
        'commission_currency' => 'JPY',
        'commission_rate_to_base' => '0.01000000',
        'commission_rate_base' => 'USD',
    ]);

    expect($conversion->baseCommissionMinor())->toBe(1500);

    $conversion->commission_currency = 'USD';
    $conversion->commission_minor = 2500;
    $conversion->commission_rate_to_base = '0.30000000';
    $conversion->commission_rate_base = 'KWD';

    expect($conversion->baseCommissionMinor())->toBe(7500);
});

test('unstamped commission valuation cannot substitute current rates for missing history', function (): void {
    historicalRatesConfig();
    $conversion = new AffiliateConversion([
        'commission_minor' => 400,
        'commission_currency' => 'MYR',
        'occurred_at' => CarbonImmutable::parse('2025-01-01'),
    ]);

    expect($conversion->baseCommissionMinor())->toBeNull();

    $conversion->occurred_at = CarbonImmutable::parse('2026-02-01');

    expect($conversion->baseCommissionMinor())->toBe(100);
});

test('persisted decimal rate retains all eight digits when converting large signed amounts', function (): void {
    $affiliate = historicalRatesAffiliate();
    $conversion = AffiliateConversion::create([
        'affiliate_id' => $affiliate->id,
        'affiliate_code' => $affiliate->code,
        'order_reference' => 'ORD-HIST-EXACT',
        'commission_minor' => 10000000000,
        'commission_currency' => 'MYR',
        'commission_rate_to_base' => '12345678.12345678',
        'commission_rate_base' => 'USD',
        'status' => ApprovedConversion::class,
        'occurred_at' => CarbonImmutable::parse('2026-02-01'),
    ])->refresh();

    expect($conversion->commission_rate_to_base)->toBe('12345678.12345678')
        ->and($conversion->baseCommissionMinor())->toBe(123456781234567800);

    $conversion->commission_minor = -10000000000;

    expect($conversion->baseCommissionMinor())->toBe(-123456781234567800);

    $conversion->commission_minor = PHP_INT_MAX;

    expect($conversion->baseCommissionMinor())->toBeNull();
});

test('daily totals suppress a representable revenue when commission conversion overflows', function (): void {
    historicalRatesConfig();
    $affiliate = historicalRatesAffiliate();
    $day = CarbonImmutable::parse('2026-02-01');

    foreach (['USD' => PHP_INT_MAX, 'MYR' => 4] as $currency => $commission) {
        AffiliateDailyStat::create([
            'affiliate_id' => $affiliate->id, 'date' => $day, 'currency' => $currency,
            'clicks' => 1, 'unique_clicks' => 1, 'conversions' => 1,
            'revenue_cents' => 4000, 'commission_cents' => $commission,
        ]);
    }

    $stats = app(DailyStatsReader::class)->getAggregatedStats((string) $affiliate->getKey(), $day, $day);
    expect($stats['converted'])->toBeFalse()
        ->and($stats['revenue_cents'])->toBeNull()
        ->and($stats['commission_cents'])->toBeNull()
        ->and($stats['epc_cents'])->toBeNull()
        ->and($stats['by_currency']['USD']['commission_cents'])->toBe(PHP_INT_MAX);
});
