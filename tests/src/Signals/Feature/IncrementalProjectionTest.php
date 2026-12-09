<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\Signals\Exceptions\SignalRetentionExpired;
use AIArmada\Signals\Features\Ingestion\Actions\AcceptSignalInbox;
use AIArmada\Signals\Features\Ingestion\Actions\IngestSignalEvent;
use AIArmada\Signals\Features\Ingestion\Actions\PruneSignalTelemetry;
use AIArmada\Signals\Features\Ingestion\Api\LiveActivityReportRead;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Queries\ReadIngestionHealth;
use AIArmada\Signals\Features\Reporting\Actions\AggregateDailyMetrics;
use AIArmada\Signals\Features\Reporting\Actions\ProcessSignalProjections;
use AIArmada\Signals\Features\Reporting\Models\SignalDailyMetric;
use AIArmada\Signals\Features\Reporting\Models\SignalHourlyMetric;
use AIArmada\Signals\Features\Reporting\Models\SignalProjectionWork;
use Carbon\CarbonImmutable;

uses(SignalsTestCase::class);

it('refreshes only newly accepted local days and UTC hours, including a session crossing midnight', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Incremental', 'slug' => 'incremental', 'timezone' => 'Asia/Kuala_Lumpur', 'currency' => 'MYR']);
    $ingest = app(IngestSignalEvent::class);
    $base = ['event_name' => 'page_view', 'event_category' => 'page_view', 'session_identifier' => 'projection-session', 'session_started_at' => '2026-12-01T15:59:00Z', 'anonymous_id' => 'projection-visitor'];
    $ingest->handle($property, $base + ['idempotency_key' => 'projection-1', 'occurred_at' => '2026-12-01T15:59:00Z'], false);
    expect(app(ReadIngestionHealth::class)->snapshot($property->id)['projections']['pending'])->toBe(1);
    $worker = app(ProcessSignalProjections::class);

    expect($worker->run())->toBe(['processed' => 1, 'days' => 1, 'hours' => 1])
        ->and(SignalDailyMetric::query()->sole()->bounced_sessions)->toBe(1);

    $ingest->handle($property, $base + ['idempotency_key' => 'projection-2', 'occurred_at' => '2026-12-02T00:01:00+08:00'], false);
    expect($worker->run())->toBe(['processed' => 1, 'days' => 2, 'hours' => 2])
        ->and($worker->run())->toBe(['processed' => 0, 'days' => 0, 'hours' => 0])
        ->and(SignalProjectionWork::query()->count())->toBe(0)
        ->and(SignalDailyMetric::query()->where('date', '2026-12-01')->sole()->bounced_sessions)->toBe(0)
        ->and(SignalDailyMetric::query()->where('date', '2026-12-02')->sole()->events)->toBe(1)
        ->and(SignalHourlyMetric::query()->sum('events'))->toBe(2)
        ->and(SignalHourlyMetric::query()->sum('sessions'))->toBe(1);

    $activity = app(LiveActivityReportRead::class);
    $first = $activity->page($property->id, limit: 1);
    $second = $activity->page($property->id, after: $first['next'], limit: 1);
    expect($first['items'])->toHaveCount(1)
        ->and($second['items'])->toHaveCount(1)
        ->and($first['items'][0]['id'])->not->toBe($second['items'][0]['id'])
        ->and($second['next'])->toBeNull();
});

it('finalizes historical rollups before raw pruning and rejects observations that would reopen them', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Finalized', 'slug' => 'finalized', 'timezone' => 'Asia/Kuala_Lumpur', 'currency' => 'MYR']);
    $old = CarbonImmutable::now()->subDays(100);
    $payload = ['event_name' => 'custom.finalized', 'occurred_at' => $old->toISOString()];
    $ingest = app(IngestSignalEvent::class);
    $ingest->handle($property, $payload + ['idempotency_key' => 'old-a'], false);
    $ingest->handle($property, $payload + ['idempotency_key' => 'old-b'], false);

    $prune = app(PruneSignalTelemetry::class);
    expect($prune->run(1))->toBe(0);
    app(ProcessSignalProjections::class)->run();

    $day = $old->setTimezone($property->timezone)->toDateString();
    expect(SignalDailyMetric::query()->where('date', $day)->sole()->events)->toBe(2)
        ->and($prune->run(1))->toBe(1)
        ->and($property->fresh()->raw_pruned_before)->not->toBeNull()
        ->and($property->events()->count())->toBe(1)
        ->and(fn () => $ingest->handle($property, $payload + ['idempotency_key' => 'old-c'], false))->toThrow(SignalRetentionExpired::class)
        ->and(fn () => app(AcceptSignalInbox::class)->accept($property, $payload + ['idempotency_key' => 'old-d'], false))->toThrow(SignalRetentionExpired::class)
        ->and(fn () => app(AggregateDailyMetrics::class)->aggregateForDate(CarbonImmutable::parse($day), $property->id))->toThrow(SignalRetentionExpired::class)
        ->and($prune->run(1))->toBe(1);

    $ingest->handle($property, ['event_name' => 'custom.current', 'idempotency_key' => 'current'], false);
    app(ProcessSignalProjections::class)->run();

    expect(SignalDailyMetric::query()->where('date', $day)->sole()->events)->toBe(2)
        ->and(SignalHourlyMetric::query()->sum('events'))->toBe(3)
        ->and($property->events()->count())->toBe(1);
});
