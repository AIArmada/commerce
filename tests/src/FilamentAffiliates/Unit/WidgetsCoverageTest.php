<?php

declare(strict_types=1);

use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\States\Active;
use AIArmada\CommerceSupport\Persistence\OwnerCache;
use AIArmada\CommerceSupport\Settings\ExchangeRateSettings;
use AIArmada\FilamentAffiliates\Features\Reporting\EntryPoints\Filament\Widgets\AffiliateStatsWidget;
use AIArmada\FilamentAffiliates\Features\Reporting\EntryPoints\Filament\Widgets\PerformanceOverviewWidget;
use AIArmada\FilamentAffiliates\Features\Reporting\Queries\AffiliateStatsAggregator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

beforeEach(function (): void {
    AffiliateConversion::query()->delete();
    Affiliate::query()->delete();
});

it('AffiliateStatsWidget builds stats', function (): void {
    $this->app->instance(AffiliateStatsAggregator::class, new class
    {
        public function overview(): array
        {
            return [
                'active_affiliates' => 2,
                'total_affiliates' => 5,
                'pending_affiliates' => 1,
                'pending_commission_minor' => 12345,
                'paid_commission_minor' => 67890,
                'commission_currency' => 'USD',
                'commission_converted' => false,
                'conversion_rate' => 12.3,
            ];
        }
    });

    $widget = new AffiliateStatsWidget;

    $reflection = new ReflectionClass($widget);
    $method = $reflection->getMethod('getStats');

    $stats = $method->invoke($widget);

    expect($stats)->toBeArray()->and(count($stats))->toBe(5);
});

it('PerformanceOverviewWidget builds stats and computes changes', function (): void {
    Carbon::setTestNow('2024-03-15 12:00:00');
    OwnerCache::forget(null, 'filament-affiliates.performance-overview');

    $affiliate = Affiliate::create([
        'code' => 'PERF-' . Str::uuid(),
        'name' => 'Perf Affiliate',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 500,
        'currency' => 'USD',
    ]);

    AffiliateConversion::create([
        'affiliate_id' => $affiliate->getKey(),
        'affiliate_code' => $affiliate->code,
        'external_reference' => 'ORDER-MONTH',
        'value_minor' => 9000,
        'commission_minor' => 1000,
        'commission_currency' => 'USD',
        'status' => ApprovedConversion::class,
        'occurred_at' => now()->startOfMonth()->addDay(),
    ]);

    AffiliateConversion::create([
        'affiliate_id' => $affiliate->getKey(),
        'affiliate_code' => $affiliate->code,
        'external_reference' => 'ORDER-LAST',
        'value_minor' => 4000,
        'commission_minor' => 500,
        'commission_currency' => 'USD',
        'status' => ApprovedConversion::class,
        'occurred_at' => now()->subMonth()->startOfMonth()->addDays(9),
    ]);

    $widget = new PerformanceOverviewWidget;

    $reflection = new ReflectionClass($widget);
    $method = $reflection->getMethod('getStats');

    $stats = $method->invoke($widget);

    expect($stats)->toBeArray()->and(count($stats))->toBe(4)
        ->and($stats[1]->getDescription())->toBe('+125.0% from last month');
});

it('PerformanceOverviewWidget counts roots in both months and nets signed adjustments', function (): void {
    Carbon::setTestNow('2024-03-15 12:00:00');
    $affiliate = Affiliate::create([
        'code' => 'PERF-ADJUST-' . Str::uuid(),
        'name' => 'Performance Adjustment Affiliate',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 500,
        'currency' => 'USD',
    ]);

    foreach ([now()->startOfMonth()->addDay(), now()->subMonth()->startOfMonth()->addDay()] as $occurredAt) {
        $attributes = [
            'affiliate_id' => $affiliate->getKey(),
            'affiliate_code' => $affiliate->code,
            'commission_currency' => 'USD',
            'status' => ApprovedConversion::class,
            'occurred_at' => $occurredAt,
        ];
        $root = AffiliateConversion::create($attributes + [
            'conversion_type' => 'external',
            'value_minor' => 10000,
            'commission_minor' => 1000,
        ]);
        AffiliateConversion::create($attributes + [
            'conversion_type' => 'adjustment',
            'parent_conversion_id' => $root->getKey(),
            'value_minor' => -4000,
            'commission_minor' => -400,
        ]);
    }

    $stats = (new ReflectionMethod(PerformanceOverviewWidget::class, 'computeStats'))->invoke(new PerformanceOverviewWidget, null);

    expect($stats['this_month_conversions'])->toBe(1)
        ->and($stats['last_month_conversions'])->toBe(1)
        ->and($stats['this_month_revenue'])->toBe(6000)
        ->and($stats['last_month_revenue'])->toBe(6000)
        ->and($stats['this_month_commission'])->toBe(600);
});

it('PerformanceOverviewWidget refuses to trend mixed-currency revenue without rates', function (): void {
    Carbon::setTestNow('2024-03-15 12:00:00');
    OwnerCache::forget(null, 'filament-affiliates.performance-overview');

    $affiliate = Affiliate::create([
        'code' => 'PERFMC-' . Str::uuid(),
        'name' => 'Perf MC Affiliate',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 500,
        'currency' => 'USD',
    ]);

    AffiliateConversion::create([
        'affiliate_id' => $affiliate->getKey(),
        'affiliate_code' => $affiliate->code,
        'external_reference' => 'ORDER-MC-USD',
        'value_minor' => 9000,
        'commission_minor' => 1000,
        'commission_currency' => 'USD',
        'status' => ApprovedConversion::class,
        'occurred_at' => now()->startOfMonth()->addDay(),
    ]);

    AffiliateConversion::create([
        'affiliate_id' => $affiliate->getKey(),
        'affiliate_code' => $affiliate->code,
        'external_reference' => 'ORDER-MC-MYR',
        'value_minor' => 42300,
        'commission_minor' => 4700,
        'commission_currency' => 'MYR',
        'status' => ApprovedConversion::class,
        'occurred_at' => now()->startOfMonth()->addDays(2),
    ]);

    $widget = new PerformanceOverviewWidget;

    $reflection = new ReflectionClass($widget);
    $method = $reflection->getMethod('getStats');

    $stats = $method->invoke($widget);

    expect($stats[1]->getDescription())->toBe('Mixed currencies — set exchange rates');

    $totals = (new ReflectionMethod(PerformanceOverviewWidget::class, 'computeStats'))->invoke($widget, null);
    expect($totals['this_month_revenue'])->toBeNull()
        ->and($totals['last_month_revenue'])->toBe(0)
        ->and($totals['this_month_commission'])->toBeNull();
});

it('RealTimeActivityWidget shows neutral reference semantics', function (): void {
    $repositoryRoot = dirname(__DIR__, 4);
    $source = file_get_contents($repositoryRoot . '/packages/filament-affiliates/src/Features/Reporting/EntryPoints/Filament/Widgets/RealTimeActivityWidget.php');

    expect($source)
        ->toContain("TextColumn::make('external_reference')")
        ->toContain("->label('Reference')")
        ->toContain("TextColumn::make('value_minor')")
        ->toContain("->label('Value')");
});

it('PerformanceOverviewWidget retains live totals without historical rates and withholds only the trend', function (): void {
    Carbon::setTestNow('2026-03-31 12:00:00');
    config(['affiliates.currency.default' => 'USD']);
    (new ExchangeRateSettings(['base' => 'USD', 'rates' => ['MYR' => 5.0], 'history' => []]))->save();
    $affiliate = Affiliate::create([
        'code' => 'PERF-LIVE-' . Str::uuid(),
        'name' => 'Performance Affiliate',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 500,
        'currency' => 'USD',
    ]);

    foreach ([
        ['2026-03-31 10:00:00', 'USD', 100],
        ['2026-03-31 11:00:00', 'MYR', 500],
        ['2026-02-28 12:00:00', 'MYR', 500],
        ['2026-03-31 18:00:00', 'USD', 1000],
    ] as $index => [$date, $currency, $amount]) {
        AffiliateConversion::create([
            'affiliate_id' => $affiliate->getKey(),
            'affiliate_code' => $affiliate->code,
            'external_reference' => 'PERF-LIVE-' . $index,
            'value_minor' => $amount,
            'commission_minor' => $amount,
            'commission_currency' => $currency,
            'status' => ApprovedConversion::class,
            'occurred_at' => Carbon::parse($date),
        ]);
    }

    OwnerCache::forget(null, 'filament-affiliates.performance-overview');
    $widget = new PerformanceOverviewWidget;
    $totals = (new ReflectionMethod(PerformanceOverviewWidget::class, 'computeStats'))->invoke($widget, null);
    $stats = (new ReflectionMethod(PerformanceOverviewWidget::class, 'getStats'))->invoke($widget);

    expect($totals['this_month_conversions'])->toBe(2)
        ->and($totals['last_month_conversions'])->toBe(1)
        ->and($totals['this_month_revenue'])->toBe(200)
        ->and($totals['this_month_commission'])->toBe(200)
        ->and($totals['last_month_revenue'])->toBeNull()
        ->and($totals['converted'])->toBeTrue()
        ->and($stats[1]->getDescription())->toBe('Last month valuation unavailable');
});
