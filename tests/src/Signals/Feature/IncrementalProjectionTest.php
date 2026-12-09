<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\Signals\Features\Ingestion\Actions\IngestSignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Reporting\Actions\ProcessSignalProjections;
use AIArmada\Signals\Features\Reporting\Models\SignalDailyMetric;
use AIArmada\Signals\Features\Reporting\Models\SignalHourlyMetric;
use AIArmada\Signals\Features\Reporting\Models\SignalProjectionWork;

uses(SignalsTestCase::class);

it('refreshes only newly accepted local days and UTC hours, including a session crossing midnight', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Incremental', 'slug' => 'incremental', 'timezone' => 'Asia/Kuala_Lumpur', 'currency' => 'MYR']);
    $ingest = app(IngestSignalEvent::class);
    $base = ['event_name' => 'page_view', 'event_category' => 'page_view', 'session_identifier' => 'projection-session', 'session_started_at' => '2026-12-01T15:59:00Z', 'anonymous_id' => 'projection-visitor'];
    $ingest->handle($property, $base + ['idempotency_key' => 'projection-1', 'occurred_at' => '2026-12-01T15:59:00Z'], false);
    $worker = app(ProcessSignalProjections::class);

    expect($worker->run())->toBe(['processed' => 1, 'days' => 1, 'hours' => 1])
        ->and(SignalDailyMetric::query()->sole()->bounced_sessions)->toBe(1);

    $ingest->handle($property, $base + ['idempotency_key' => 'projection-2', 'occurred_at' => '2026-12-01T16:01:00Z'], false);
    expect($worker->run())->toBe(['processed' => 1, 'days' => 2, 'hours' => 2])
        ->and($worker->run())->toBe(['processed' => 0, 'days' => 0, 'hours' => 0])
        ->and(SignalProjectionWork::query()->count())->toBe(0)
        ->and(SignalDailyMetric::query()->where('date', '2026-12-01')->sole()->bounced_sessions)->toBe(0)
        ->and(SignalDailyMetric::query()->where('date', '2026-12-02')->sole()->events)->toBe(1)
        ->and(SignalHourlyMetric::query()->sum('events'))->toBe(2)
        ->and(SignalHourlyMetric::query()->sum('sessions'))->toBe(1);
});
