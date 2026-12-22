<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\Signals\Features\Ingestion\Actions\ResolveBrowserProperty;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Support\BrowserContextCache;
use AIArmada\Signals\Features\Reporting\Models\SignalDailyMetric;
use AIArmada\Signals\Features\Reporting\Queries\SignalsDashboardService;
use Carbon\CarbonImmutable;
use Illuminate\Cache\ArrayStore;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;

uses(SignalsTestCase::class);

beforeEach(function (): void {
    config()->set('cache.serializable_classes', false);
    $repository = Cache::repository(new ArrayStore(serializesValues: true, serializableClasses: false));
    Cache::extend('signals-serializing', fn (): Repository => $repository);
    config()->set('cache.stores.signals-serializing', ['driver' => 'signals-serializing']);
    config()->set('cache.default', 'signals-serializing');
    config()->set('signals.integrations.browser.tracked_property.auto_create', false);
});

it('resolves existing and missing browser properties without serializing php objects', function (): void {
    config()->set('signals.integrations.browser.tracked_property.slug', 'missing-browser-property');

    $resolver = app(ResolveBrowserProperty::class);
    $cache = app(BrowserContextCache::class);

    expect($resolver->resolve())->toBeNull();
    $cache->flush();
    expect($resolver->resolve())->toBeNull();

    $property = TrackedProperty::query()->create([
        'name' => 'Serializing Browser Property',
        'slug' => 'serializing-browser-property',
        'write_key' => 'serializing-write-key-0000000000000000',
        'type' => 'website',
        'timezone' => 'UTC',
        'currency' => 'MYR',
        'is_active' => true,
    ]);
    config()->set('signals.integrations.browser.tracked_property.slug', $property->slug);
    $cache->flush();

    $first = $resolver->resolve();
    $cache->flush();
    $second = $resolver->resolve();

    expect($first)->not->toBeNull()
        ->and($first?->id)->toBe((string) $property->id)
        ->and($first?->writeKey)->toBe('serializing-write-key-0000000000000000')
        ->and($second)->not->toBeNull()
        ->and($second?->id)->toBe((string) $property->id)
        ->and($second?->writeKey)->toBe('serializing-write-key-0000000000000000');
});

it('caches dashboard summary and trend without serializing stdClass rows', function (): void {
    $property = TrackedProperty::query()->create([
        'name' => 'Serializing Dashboard Property',
        'slug' => 'serializing-dashboard-property',
        'currency' => 'MYR',
        'timezone' => 'UTC',
        'is_active' => true,
    ]);
    $date = CarbonImmutable::parse('2026-12-01', 'UTC');

    SignalDailyMetric::query()->create([
        'tracked_property_id' => $property->id,
        'date' => $date->toDateString(),
        'currency' => 'MYR',
        'unique_identities' => 2,
        'unique_visitors' => 3,
        'unlinked_visitors' => 1,
        'converted_visitors' => 1,
        'unlinked_converted_visitors' => 0,
        'sessions' => 4,
        'bounced_sessions' => 1,
        'active_duration_milliseconds' => 25000,
        'page_views' => 10,
        'screen_views' => 0,
        'events' => 12,
        'conversions' => 1,
        'revenue_minor' => 15000,
        'refunded_minor' => 2000,
    ]);

    $service = app(SignalsDashboardService::class);
    $firstSummary = $service->summary($property->id, $date->startOfDay(), $date->endOfDay());
    $secondSummary = $service->summary($property->id, $date->startOfDay(), $date->endOfDay());
    $firstTrend = $service->trend($property->id, $date->startOfDay(), $date->endOfDay());
    $secondTrend = $service->trend($property->id, $date->startOfDay(), $date->endOfDay());

    expect($firstSummary['events'])->toBe(12)
        ->and($firstSummary['revenue_minor'])->toBe(15000)
        ->and($firstSummary['refunded_minor'])->toBe(2000)
        ->and($firstSummary['net_revenue_minor'])->toBe(13000)
        ->and($secondSummary)->toBe($firstSummary)
        ->and($firstTrend)->toHaveCount(1)
        ->and($firstTrend[0]['date'])->toBe('2026-12-01')
        ->and($firstTrend[0]['events'])->toBe(12)
        ->and($firstTrend[0]['revenue_minor'])->toBe(15000)
        ->and($firstTrend[0]['net_revenue_minor'])->toBe(13000)
        ->and($secondTrend)->toBe($firstTrend);
});
