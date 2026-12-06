<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentSignals\FilamentSignalsTestCase;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\AcquisitionReport;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\ContentPerformanceReport;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\JourneyReport;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\LiveActivityReport;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\PageViewsReport;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use Filament\Tables\Table;

uses(FilamentSignalsTestCase::class);

it('uses configured labels and searchable report columns', function (): void {
    config()->set('filament-signals.resources.labels.outcomes', 'Registrations');
    config()->set('filament-signals.resources.labels.monetary_value', 'Donations');

    $acquisition = app(AcquisitionReport::class);
    $acquisitionTable = $acquisition->table(Table::make($acquisition));

    expect($acquisitionTable->getColumn('acquisition_campaign')?->isSearchable())->toBeTrue();

    $content = app(ContentPerformanceReport::class);
    $contentTable = $content->table(Table::make($content));

    expect($contentTable->getColumn('content_path')?->getSearchColumns(new SignalEvent))->toBe(['path']);

    foreach ([$acquisitionTable, $contentTable] as $table) {
        expect($table->getColumn('conversions')?->getLabel())->toBe('Registrations')
            ->and($table->getColumn('revenue_minor')?->getLabel())->toBe('Donations');
    }

    $live = app(LiveActivityReport::class);
    $liveTable = $live->table(Table::make($live));

    expect($liveTable->getColumn('revenue_minor')?->getLabel())->toBe('Donations')
        ->and($liveTable->getColumn('session.country_code'))->not->toBeNull();
});

it('searches journey breakdowns by the underlying session columns', function (): void {
    $page = app(JourneyReport::class);
    $table = $page->table(Table::make($page));
    $column = $table->getColumn('journey_breakdown_value');

    expect($column)->not()->toBeNull()
        ->and($column?->getSearchColumns(new SignalEvent))->toBe(['entry_path', 'exit_path', 'country', 'device_type', 'browser', 'os', 'utm_source', 'utm_medium', 'utm_campaign']);
});

it('allows only absolute HTTP and HTTPS report links', function (): void {
    $page = app(PageViewsReport::class);
    $method = new ReflectionMethod($page, 'safeReportUrl');

    expect($method->invoke($page, 'https://example.com/page'))->toBe('https://example.com/page')
        ->and($method->invoke($page, 'http://example.com/page'))->toBe('http://example.com/page')
        ->and($method->invoke($page, 'javascript:alert(1)'))->toBeNull()
        ->and($method->invoke($page, 'ftp://example.com/page'))->toBeNull()
        ->and($method->invoke($page, '//example.com/page'))->toBeNull()
        ->and($method->invoke($page, null))->toBeNull();
});
