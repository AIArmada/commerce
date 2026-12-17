<?php

declare(strict_types=1);

use AIArmada\Affiliates\Enums\CommissionRuleType;
use AIArmada\Affiliates\Features\Commissions\Api\PerformanceBonusCalculation;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Payouts\Api\PayoutReconciliationQueries;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayout;
use AIArmada\Affiliates\Features\Payouts\States\PendingPayout;
use AIArmada\Affiliates\Features\Reporting\Api\ReportingApi;
use AIArmada\Affiliates\Settings\AffiliateBonusSettings;
use AIArmada\Affiliates\States\Active;
use AIArmada\CommerceSupport\Settings\ExchangeRateSettings;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Artisan;

beforeEach(function (): void {
    Artisan::call('settings:clear-cache');
});

function settlementAffiliate(string $code, ?string $id = null): Affiliate
{
    return Affiliate::create(array_filter([
        'id' => $id,
        'code' => $code,
        'name' => 'Settlement Test',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'USD',
    ]));
}

function settlementRates(): void
{
    (new ExchangeRateSettings([
        'base' => 'USD',
        'rates' => ['MYR' => 4.7],
        'history' => ['2026-01-01' => ['MYR' => 4.0]],
    ]))->save();
}

test('reconciliation report discloses conversion provenance and uses period-end rates', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-06-15 12:00:00'));
    settlementRates();

    $affiliate = settlementAffiliate('SETTLE001');

    foreach ([['USD', 10000, 'SETTLE-USD'], ['MYR', 47000, 'SETTLE-MYR']] as [$currency, $total, $ref]) {
        AffiliatePayout::create([
            'reference' => $ref,
            'payee_type' => $affiliate->getMorphClass(),
            'payee_id' => $affiliate->id,
            'total_minor' => $total,
            'currency' => $currency,
            'status' => PendingPayout::class,
            'created_at' => CarbonImmutable::parse('2026-06-15 12:00:00'),
        ]);
    }

    $this->travelTo(CarbonImmutable::parse('2027-01-01 12:00:00'));
    $report = app(PayoutReconciliationQueries::class)->generateReport('2026-01-01', '2026-12-31');

    expect($report['by_currency'])->toHaveKeys(['USD', 'MYR'])
        ->and($report['summary']['converted'])->toBeTrue()
        ->and($report['summary']['total_amount_minor'])->toBe(87000)
        ->and($report['summary']['conversion'])->toBe([
            'currency' => 'MYR',
            'as_of' => '2026-12-31',
            'source' => 'SettingsExchangeRateProvider',
            'rate_dates' => ['MYR' => '2026-01-01'],
        ]);
});

test('report summaries disclose conversion provenance', function (): void {
    $this->travelTo(CarbonImmutable::parse('2027-01-01 12:00:00'));
    settlementRates();

    $affiliate = settlementAffiliate('SETTLE002');
    $start = CarbonImmutable::parse('2026-06-01');
    $end = CarbonImmutable::parse('2026-06-30');

    foreach ([['USD', 10000, 'SETTLE-SUM-USD'], ['MYR', 40000, 'SETTLE-SUM-MYR']] as [$currency, $value, $ref]) {
        AffiliateConversion::create([
            'affiliate_id' => $affiliate->id,
            'affiliate_code' => $affiliate->code,
            'order_reference' => $ref,
            'value_minor' => $value,
            'commission_minor' => (int) ($value / 10),
            'commission_currency' => $currency,
            'status' => ApprovedConversion::class,
            'occurred_at' => CarbonImmutable::parse('2026-06-15 12:00:00'),
        ]);
    }

    $summary = app(ReportingApi::class)->getSummary($start, $end);

    expect($summary['converted'])->toBeTrue()
        ->and($summary['conversion'])->toBe([
            'currency' => 'MYR',
            'as_of' => '2026-06-30',
            'source' => 'SettingsExchangeRateProvider',
            'rate_dates' => ['MYR' => '2026-01-01'],
        ]);
});

test('top affiliates break ranking ties by affiliate id', function (): void {
    settlementRates();
    $affiliates = [
        settlementAffiliate('SETTLE003A', 'aaaaaaaa-0000-0000-0000-000000000002'),
        settlementAffiliate('SETTLE003B', 'aaaaaaaa-0000-0000-0000-000000000001'),
    ];
    $start = CarbonImmutable::now()->startOfMonth();
    $end = CarbonImmutable::now()->endOfMonth();

    foreach ($affiliates as $index => $affiliate) {
        AffiliateConversion::create([
            'affiliate_id' => $affiliate->id,
            'affiliate_code' => $affiliate->code,
            'order_reference' => 'SETTLE-TIE-' . $index,
            'value_minor' => 10000,
            'commission_minor' => 1000,
            'commission_currency' => 'USD',
            'status' => ApprovedConversion::class,
            'occurred_at' => CarbonImmutable::now(),
        ]);
    }

    $expected = collect($affiliates)->map(fn (Affiliate $a): string => (string) $a->id)->sort()->values()->all();
    $actual = collect(app(ReportingApi::class)->getTopAffiliates($start, $end, 10))
        ->pluck('affiliate_id')->all();

    expect($actual)->toBe($expected);
});

test('performance leaderboard breaks revenue ties by affiliate id', function (): void {
    settlementRates();
    AffiliateBonusSettings::fake([
        'topPerformerEnabled' => true,
        'topPerformerPositions' => [1 => 5000, 2 => 2500],
        'topPerformerMinRevenue' => 0,
        'topPerformerMinRevenueCurrency' => 'USD',
    ]);

    $affiliates = [
        settlementAffiliate('SETTLE004A', 'bbbbbbbb-0000-0000-0000-000000000002'),
        settlementAffiliate('SETTLE004B', 'bbbbbbbb-0000-0000-0000-000000000001'),
    ];

    foreach ($affiliates as $index => $affiliate) {
        AffiliateConversion::create([
            'affiliate_id' => $affiliate->id,
            'affiliate_code' => $affiliate->code,
            'order_reference' => 'SETTLE-BOARD-' . $index,
            'value_minor' => 10000,
            'commission_minor' => 1000,
            'commission_currency' => 'USD',
            'status' => ApprovedConversion::class,
            'occurred_at' => CarbonImmutable::now(),
        ]);
    }

    $bonuses = app(PerformanceBonusCalculation::class)->calculatePerformanceBonuses(
        CommissionRuleType::TopPerformer->value,
        CarbonImmutable::now()->startOfMonth(),
        CarbonImmutable::now()->endOfMonth(),
    );

    $expected = collect($affiliates)->map(fn (Affiliate $a): string => (string) $a->id)->sort()->values()->all();

    expect(collect($bonuses)->pluck('affiliate_id')->all())->toBe($expected);
});

test('current reporting uses undated rates without borrowing them for closed historical periods', function (): void {
    $now = CarbonImmutable::parse('2026-03-31 12:00:00');
    $this->travelTo($now);
    config(['affiliates.currency.default' => 'USD']);
    (new ExchangeRateSettings(['base' => 'USD', 'rates' => ['MYR' => 5.0], 'history' => []]))->save();
    $affiliate = settlementAffiliate('SETTLE-LIVE');

    foreach ([['USD', 100], ['MYR', 500]] as [$currency, $value]) {
        foreach ([$now->subDay(), $now, $now->addDay()] as $index => $occurred) {
            AffiliateConversion::create([
                'affiliate_id' => $affiliate->id,
                'affiliate_code' => $affiliate->code,
                'order_reference' => "SETTLE-LIVE-{$currency}-{$index}",
                'value_minor' => $value,
                'commission_minor' => $value,
                'commission_currency' => $currency,
                'status' => ApprovedConversion::class,
                'occurred_at' => $occurred,
            ]);
        }
    }

    $reports = app(ReportingApi::class);
    $current = $reports->getSummary($now->startOfDay(), $now->endOfMonth());
    $historical = $reports->getSummary($now->subDay()->startOfDay(), $now->subDay()->endOfDay());

    expect($current['revenue_minor'])->toBe(200)
        ->and($current['commission_minor'])->toBe(200)
        ->and($current['observed_until'])->toBe($now->format('Y-m-d\TH:i:s.uP'))
        ->and($current['conversion'])->toBe([
            'currency' => 'USD',
            'as_of' => null,
            'source' => 'SettingsExchangeRateProvider',
            'rate_dates' => ['MYR' => null],
        ])
        ->and($historical['revenue_minor'])->toBeNull()
        ->and($historical['commission_minor'])->toBeNull()
        ->and($historical['conversion'])->toBeNull();
});

test('settlement rows and totals share the live cutoff and include the entire historical end date', function (): void {
    settlementRates();
    $affiliate = settlementAffiliate('SETTLE-CUTOFF');
    $observed = CarbonImmutable::parse('2026-06-30 12:00:00');

    foreach ([
        ['2026-06-30 08:00:00', 'USD', 100, 'MORNING'],
        ['2026-06-30 18:00:00', 'MYR', 500, 'EVENING'],
        ['2026-07-01 00:00:00', 'USD', 1000, 'NEXT-MONTH'],
    ] as [$createdAt, $currency, $amount, $reference]) {
        $this->travelTo(CarbonImmutable::parse($createdAt));
        AffiliatePayout::create([
            'reference' => 'SETTLE-CUTOFF-' . $reference,
            'payee_type' => $affiliate->getMorphClass(),
            'payee_id' => $affiliate->id,
            'total_minor' => $amount,
            'currency' => $currency,
            'status' => PendingPayout::class,
        ]);
    }

    $queries = app(PayoutReconciliationQueries::class);
    $this->travelTo($observed);
    $live = $queries->settlementExport('2026-06-01', '2026-06-30');

    expect($live['report']['summary']['total_payouts'])->toBe(1)
        ->and($live['report']['period']['observed_until'])->toBe($observed->format('Y-m-d\TH:i:s.uP'))
        ->and($live['rows'])->toHaveCount(1)
        ->and($queries->generateReport()['summary']['total_payouts'])->toBe(1);

    $morning = AffiliatePayout::query()->where('reference', 'SETTLE-CUTOFF-MORNING')->sole();
    $evening = AffiliatePayout::query()->where('reference', 'SETTLE-CUTOFF-EVENING')->sole();

    expect($queries->summarizePayoutIds([$morning->id], '2026-06-01', '2026-06-30'))->toBe($live['report'])
        ->and(fn () => $queries->summarizePayoutIds([$morning->id, $evening->id], '2026-06-01', '2026-06-30'))->toThrow(AuthorizationException::class);

    $this->travelTo($observed->addDay());
    $closed = $queries->settlementExport('2026-06-01', '2026-06-30');

    expect($closed['report']['summary']['total_payouts'])->toBe(2)
        ->and($closed['report']['summary']['total_amount_minor'])->toBe(900)
        ->and($closed['report']['summary']['conversion']['as_of'])->toBe('2026-06-30')
        ->and($closed['rows'])->toHaveCount(2)
        ->and($queries->generateReport('2026-06-01', '2026-06-30'))->toBe($closed['report'])
        ->and($queries->summarizePayoutIds([$morning->id, $evening->id], '2026-06-01', '2026-06-30'))->toBe($closed['report']);
});
