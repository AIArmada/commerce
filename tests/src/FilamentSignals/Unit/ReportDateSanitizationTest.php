<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentSignals\FilamentSignalsTestCase;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\ConversionFunnelReport;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\GoalsReport;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\RetentionReport;
use AIArmada\FilamentSignals\Features\Reporting\Support\SignalsReportStateSanitizer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

uses(FilamentSignalsTestCase::class);

function sanitizeRange(?string $from, ?string $to): array
{
    return app(SignalsReportStateSanitizer::class)->sanitizeDateRange($from, $to);
}

it('normalizes valid, reversed, malformed and excessive date ranges', function (): void {
    expect(sanitizeRange('2026-08-01', '2026-08-31'))
        ->toBe(['from' => '2026-08-01', 'to' => '2026-08-31'])
        ->and(sanitizeRange('2026-08-31', '2026-08-01'))
        ->toBe(['from' => '2026-08-01', 'to' => '2026-08-31']);

    $now = CarbonImmutable::now();

    expect(sanitizeRange('not-a-date', '2026-13-45'))
        ->toBe(['from' => $now->subDays(29)->toDateString(), 'to' => $now->toDateString()]);

    $range = sanitizeRange('2020-01-01', '2026-09-01');
    $limit = SignalsReportStateSanitizer::MAX_DATE_RANGE_DAYS - 1;

    expect($range)->toBe([
        'from' => CarbonImmutable::parse('2026-09-01')->subDays($limit)->toDateString(),
        'to' => '2026-09-01',
    ]);
});

it('reuses a report within a render and recomputes after its date filter changes', function (string $pageClass, string $rowsMethod): void {
    $page = new $pageClass;
    $page->dateFrom = '2026-08-01';
    $page->dateTo = '2026-08-31';

    $connection = DB::connection();
    $connection->enableQueryLog();
    $connection->flushQueryLog();

    try {
        $summary = $page->getSummary();
        $firstQueryCount = count($connection->getQueryLog());
        $page->$rowsMethod();

        expect($firstQueryCount)->toBeGreaterThan(0)
            ->and(count($connection->getQueryLog()))->toBe($firstQueryCount)
            ->and($page->getSummary())->toBe($summary);

        $page->dateFrom = '2026-09-01';
        $page->dateTo = '2026-09-30';
        $page->getSummary();

        expect(count($connection->getQueryLog()))->toBeGreaterThan($firstQueryCount);
    } finally {
        $connection->disableQueryLog();
    }
})->with([
    'conversion funnel' => [ConversionFunnelReport::class, 'getStages'],
    'goals' => [GoalsReport::class, 'getRows'],
    'retention' => [RetentionReport::class, 'getRows'],
]);
