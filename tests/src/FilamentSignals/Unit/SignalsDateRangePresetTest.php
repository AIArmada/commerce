<?php

declare(strict_types=1);

use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\LiveActivityReport;
use AIArmada\FilamentSignals\Features\Reporting\Support\SignalsDateRangePreset;
use Carbon\CarbonImmutable;

it('resolves every calendar date preset accurately including week and month boundaries', function (SignalsDateRangePreset $preset, string $now, string $expectedFrom, string $expectedTo): void {
    expect($preset->resolve(CarbonImmutable::parse($now)))
        ->toBe(['from' => $expectedFrom, 'to' => $expectedTo]);
})->with([
    'today' => [SignalsDateRangePreset::Today, '2026-03-31 14:30:00', '2026-03-31', '2026-03-31'],
    'yesterday' => [SignalsDateRangePreset::Yesterday, '2026-03-31 14:30:00', '2026-03-30', '2026-03-30'],
    'last 7 days' => [SignalsDateRangePreset::Last7Days, '2026-03-31 14:30:00', '2026-03-25', '2026-03-31'],
    'this week on tuesday' => [SignalsDateRangePreset::ThisWeek, '2026-03-31 14:30:00', '2026-03-30', '2026-03-31'],
    'this week on sunday' => [SignalsDateRangePreset::ThisWeek, '2026-03-01 10:00:00', '2026-02-23', '2026-03-01'],
    'last week on tuesday' => [SignalsDateRangePreset::LastWeek, '2026-03-31 14:30:00', '2026-03-23', '2026-03-29'],
    'last week on sunday' => [SignalsDateRangePreset::LastWeek, '2026-03-01 10:00:00', '2026-02-16', '2026-02-22'],
    'last 30 days' => [SignalsDateRangePreset::Last30Days, '2026-03-31 14:30:00', '2026-03-02', '2026-03-31'],
    'this month' => [SignalsDateRangePreset::ThisMonth, '2026-03-31 14:30:00', '2026-03-01', '2026-03-31'],
    'last month without overflow from mar 31' => [SignalsDateRangePreset::LastMonth, '2026-03-31 14:30:00', '2026-02-01', '2026-02-28'],
    'last month leap year feb' => [SignalsDateRangePreset::LastMonth, '2024-03-31 09:00:00', '2024-02-01', '2024-02-29'],
    'last month crossing year' => [SignalsDateRangePreset::LastMonth, '2026-01-15 09:00:00', '2025-12-01', '2025-12-31'],
    'last 90 days' => [SignalsDateRangePreset::Last90Days, '2026-03-31 14:30:00', '2026-01-01', '2026-03-31'],
    'this quarter' => [SignalsDateRangePreset::ThisQuarter, '2026-05-20 08:00:00', '2026-04-01', '2026-05-20'],
    'last quarter crossing year' => [SignalsDateRangePreset::LastQuarter, '2026-01-15 08:00:00', '2025-10-01', '2025-12-31'],
    'this year' => [SignalsDateRangePreset::ThisYear, '2026-05-20 08:00:00', '2026-01-01', '2026-05-20'],
    'last year' => [SignalsDateRangePreset::LastYear, '2026-05-20 08:00:00', '2025-01-01', '2025-12-31'],
]);

it('filters date presets to match maximum allowed day windows', function (): void {
    $ninetyDayKeys = array_keys(SignalsDateRangePreset::options(90));
    $fullYearKeys = array_keys(SignalsDateRangePreset::options(366));

    expect($ninetyDayKeys)->toBe([
        'today',
        'yesterday',
        'last7days',
        'this_week',
        'last_week',
        'last30days',
        'this_month',
        'last_month',
        'last90days',
    ])
        ->and($fullYearKeys)->toContain('this_quarter', 'last_quarter', 'this_year', 'last_year')
        ->and(SignalsDateRangePreset::options(90))->toHaveKey('today', 'Today')
        ->and(SignalsDateRangePreset::options(90))->toHaveKey('this_week', 'This week')
        ->and(SignalsDateRangePreset::options(90))->toHaveKey('last_week', 'Last week')
        ->and(SignalsDateRangePreset::options(90))->toHaveKey('this_month', 'This month')
        ->and(SignalsDateRangePreset::options(90))->toHaveKey('last_month', 'Last month');
});

it('formats live activity durations and sanitizes invalid window values', function (): void {
    $page = new LiveActivityReport;

    expect($page->formatDurationMs(0))->toBe('0s')
        ->and($page->formatDurationMs(45200))->toBe('45s')
        ->and($page->formatDurationMs(120000))->toBe('2m')
        ->and($page->formatDurationMs(125000))->toBe('2m 5s')
        ->and($page->formatDurationMs(3600000))->toBe('1h')
        ->and($page->formatDurationMs(3720000))->toBe('1h 2m');

    $page->liveWindowMinutes = 999;
    $page->updatedLiveWindowMinutes();
    expect($page->liveWindowMinutes)->toBe(5);

    $page->liveWindowMinutes = 15;
    $page->updatedLiveWindowMinutes();
    expect($page->liveWindowMinutes)->toBe(15);
});
