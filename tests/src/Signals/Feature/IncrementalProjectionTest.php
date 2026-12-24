<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\Signals\Exceptions\SignalRetentionExpired;
use AIArmada\Signals\Features\Ingestion\Actions\AcceptSignalInbox;
use AIArmada\Signals\Features\Ingestion\Actions\IngestSignalEvent;
use AIArmada\Signals\Features\Ingestion\Actions\PruneSignalTelemetry;
use AIArmada\Signals\Features\Ingestion\Api\DailyTelemetryRead;
use AIArmada\Signals\Features\Ingestion\Api\LiveActivityReportRead;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Queries\ReadIngestionHealth;
use AIArmada\Signals\Features\Reporting\Actions\AggregateDailyMetrics;
use AIArmada\Signals\Features\Reporting\Actions\ProcessSignalProjections;
use AIArmada\Signals\Features\Reporting\Api\DashboardRead;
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
    expect($prune->run(1)['total'])->toBe(0);
    app(ProcessSignalProjections::class)->run();

    $day = $old->setTimezone($property->timezone)->toDateString();
    expect(SignalDailyMetric::query()->where('date', $day)->sole()->events)->toBe(2)
        ->and($prune->run(1)['total'])->toBe(2)
        ->and($property->fresh()->raw_pruned_before)->not->toBeNull()
        ->and($property->events()->count())->toBe(0)
        ->and(fn () => $ingest->handle($property, $payload + ['idempotency_key' => 'old-c'], false))->toThrow(SignalRetentionExpired::class)
        ->and(fn () => app(AcceptSignalInbox::class)->accept($property, $payload + ['idempotency_key' => 'old-d'], false))->toThrow(SignalRetentionExpired::class)
        ->and(fn () => app(AggregateDailyMetrics::class)->aggregateForDate(CarbonImmutable::parse($day), $property->id))->toThrow(SignalRetentionExpired::class)
        ->and($prune->run(1)['total'])->toBe(0);

    $ingest->handle($property, ['event_name' => 'custom.current', 'idempotency_key' => 'current'], false);
    app(ProcessSignalProjections::class)->run();

    expect(SignalDailyMetric::query()->where('date', $day)->sole()->events)->toBe(2)
        ->and(SignalHourlyMetric::query()->sum('events'))->toBe(3)
        ->and($property->events()->count())->toBe(1);
});

it('matches exact standalone daily and hourly rollups across a fractional timezone boundary', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Fractional timezone', 'slug' => 'fractional-timezone', 'timezone' => 'Asia/Kathmandu', 'currency' => 'MYR']);
    $ingest = app(IngestSignalEvent::class);
    $base = ['event_name' => 'page_view', 'event_category' => 'page_view', 'session_identifier' => 'fractional-session', 'anonymous_id' => 'fractional-visitor', 'session_started_at' => '2026-12-01T18:00:00Z'];
    $ingest->handle($property, $base + ['idempotency_key' => 'fractional-first', 'occurred_at' => '2026-12-01T18:00:00Z'], false);
    $ingest->handle($property, $base + ['idempotency_key' => 'fractional-second', 'occurred_at' => '2026-12-01T18:30:00Z'], false);
    $ingest->handle($property, ['event_name' => 'custom.unlinked', 'idempotency_key' => 'fractional-third', 'occurred_at' => '2026-12-01T18:40:00Z'], false);

    $days = [CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2026-12-02')];
    $hours = [CarbonImmutable::parse('2026-12-01T18:00:00Z'), CarbonImmutable::parse('2026-12-01T19:00:00Z')];
    $reader = app(DailyTelemetryRead::class);
    $rows = $reader->forWindows($property->id, $days, $hours);

    foreach ($days as $day) {
        expect($rows['days'][$day->toDateString()])->toEqual($reader->forProperty($day, $property->id));
    }

    foreach ($hours as $hour) {
        expect($rows['hours'][$hour->toIso8601String()])->toEqual($reader->forHour($hour, $property->id));
    }

    expect($rows['days']['2026-12-01']->events)->toBe(1)
        ->and($rows['days']['2026-12-02']->events)->toBe(2)
        ->and($rows['hours']['2026-12-01T18:00:00+00:00']->events)->toBe(3)
        ->and($rows['hours']['2026-12-01T18:00:00+00:00']->visitors)->toBe(2)
        ->and(app(ProcessSignalProjections::class)->run()['processed'])->toBe(3)
        ->and(SignalDailyMetric::query()->sum('events'))->toBe(3)
        ->and(SignalHourlyMetric::query()->sum('events'))->toBe(3);
});

it('never reports partially retained distinct dashboard metrics as exact period counts', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Pruned dashboard', 'slug' => 'pruned-dashboard', 'timezone' => 'Asia/Kuala_Lumpur']);
    $other = TrackedProperty::query()->create(['name' => 'Complete dashboard', 'slug' => 'complete-dashboard', 'timezone' => 'Asia/Kuala_Lumpur']);
    $old = CarbonImmutable::now()->subDays(100);
    $day = CarbonImmutable::parse($old->setTimezone($property->timezone)->toDateString());
    $ingest = app(IngestSignalEvent::class);
    $ingest->handle($property, ['event_name' => 'custom.old', 'idempotency_key' => 'pruned-dashboard-old', 'occurred_at' => $old->toISOString()], false);
    $ingest->handle($property, ['event_name' => 'custom.current', 'idempotency_key' => 'pruned-dashboard-current'], false);
    app(ProcessSignalProjections::class)->run();

    $dashboard = app(DashboardRead::class);
    expect($dashboard->summary($property->id, $day, $day)['visitors'])->toBe(1);

    expect(app(PruneSignalTelemetry::class)->run(100)['total'])->toBe(1);

    $historical = $dashboard->summary($property->id, $day, $day);
    expect($historical['events'])->toBe(1)
        ->and($historical['identities'])->toBeNull()
        ->and($historical['visitors'])->toBeNull()
        ->and($historical['converted_visitors'])->toBeNull()
        ->and($historical['conversion_rate'])->toBeNull()
        ->and($dashboard->trend($property->id, $day, $day)[0]['visitors'])->toBe(1)
        ->and($dashboard->summary($other->id, $day, $day)['visitors'])->toBe(0)
        ->and($dashboard->summary(null, $day, $day)['visitors'])->toBeNull();

    $today = CarbonImmutable::parse(CarbonImmutable::now()->setTimezone($property->timezone)->toDateString());
    expect($dashboard->summary($property->id, $today, $today)['visitors'])->toBe(1);
});
