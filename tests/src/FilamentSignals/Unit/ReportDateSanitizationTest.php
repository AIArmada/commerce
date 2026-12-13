<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentSignals\FilamentSignalsTestCase;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\AcquisitionReport;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\ContentPerformanceReport;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\ConversionFunnelReport;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\DevicesReport;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\EventExplorer;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\GoalsReport;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\JourneyReport;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\LiveActivityReport;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\PageViewsReport;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\RetentionReport;
use AIArmada\FilamentSignals\Features\Reporting\Support\SignalsReportStateSanitizer;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Reporting\Models\SavedSignalReport;
use AIArmada\Signals\Features\Reporting\Models\SignalSegment;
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

it('applies saved report filters consistently across all built-in report pages', function (string $pageClass, string $type): void {
    $property = TrackedProperty::query()->create([
        'name' => 'Saved Filter Property',
        'slug' => 'saved-filter-property',
        'write_key' => 'saved-filter-property',
    ]);
    $segment = SignalSegment::query()->create([
        'name' => 'Saved Filter Segment',
        'slug' => 'saved-filter-segment',
        'conditions' => [['field' => 'path', 'operator' => 'equals', 'value' => '/saved']],
    ]);
    $report = SavedSignalReport::query()->create([
        'name' => 'Saved Filters',
        'slug' => 'saved-filters',
        'report_type' => $type,
        'tracked_property_id' => $property->id,
        'signal_segment_id' => $segment->id,
        'filters' => [
            ['key' => 'date_from', 'value' => '2026-08-01'],
            ['key' => 'date_to', 'value' => '2026-08-31'],
        ],
    ]);

    $page = new $pageClass;
    $page->savedReportId = $report->id;
    $page->mount();

    expect($page->trackedPropertyId)->toBe($property->id)
        ->and($page->signalSegmentId)->toBe($segment->id)
        ->and($page->dateFrom)->toBe('2026-08-01')
        ->and($page->dateTo)->toBe('2026-08-31');

    $page->dateFrom = '2026-07-01';
    $page->dateTo = '2026-07-31';
    $page->updatedSavedReportId();

    expect($page->dateFrom)->toBe('2026-08-01')
        ->and($page->dateTo)->toBe('2026-08-31');

    $report->update(['is_active' => false]);
    $page->updatedSavedReportId();

    expect($page->savedReportId)->toBe('');
})->with([
    'acquisition' => [AcquisitionReport::class, 'acquisition'],
    'content performance' => [ContentPerformanceReport::class, 'content_performance'],
    'conversion funnel' => [ConversionFunnelReport::class, 'conversion_funnel'],
    'devices' => [DevicesReport::class, 'devices'],
    'event explorer' => [EventExplorer::class, 'event_explorer'],
    'goals' => [GoalsReport::class, 'goals'],
    'journey' => [JourneyReport::class, 'journey'],
    'live activity' => [LiveActivityReport::class, 'live_activity'],
    'page view' => [PageViewsReport::class, 'page_view'],
    'retention' => [RetentionReport::class, 'retention'],
]);

it('opens saved stickiness reports with their required calendar range', function (string $metric, int $days): void {
    $property = TrackedProperty::query()->create(['name' => 'Stickiness', 'slug' => 'stickiness']);
    $report = SavedSignalReport::query()->create([
        'name' => 'Stickiness', 'slug' => 'stickiness', 'report_type' => 'event_explorer',
        'tracked_property_id' => $property->id, 'settings' => ['metric' => $metric],
    ]);

    $page = new EventExplorer;
    $page->savedReportId = $report->id;
    $page->mount();

    expect($page->dateFrom)->toBe(CarbonImmutable::now()->subDays($days - 1)->toDateString())
        ->and($page->dateTo)->toBe(CarbonImmutable::now()->toDateString());
})->with([['dau_wau', 7], ['dau_mau', 30]]);
