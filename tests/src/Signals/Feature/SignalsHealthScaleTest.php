<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Queries\ReadIngestionHealth;
use AIArmada\Signals\Features\Reporting\Models\SignalDailyMetric;
use AIArmada\Signals\Features\Reporting\Models\SignalHourlyMetric;
use AIArmada\Signals\Features\Reporting\Models\SignalProjectionWork;
use Carbon\CarbonImmutable;

uses(SignalsTestCase::class);

it('reports non-exact window counts, stage_lag breakdown, retained estimate shape, and expired backlog', function (): void {
    config()->set('signals.retention.days.events', 90);
    $now = CarbonImmutable::now();

    $property = TrackedProperty::query()->create([
        'name' => 'Health Scale Property',
        'slug' => 'health-scale-property',
        'write_key' => 'wk-health-scale-property',
    ]);

    $ready = SignalInbox::query()->create([
        'tracked_property_id' => $property->id,
        'consent_basis' => 'anonymous',
        'ingestion_source' => 'browser',
        'idempotency_key' => 'health-ready-1',
        'payload' => [],
        'status' => 'pending',
        'available_at' => $now->subMinutes(2),
        'occurred_at' => $now->subMinutes(2),
    ]);
    SignalInbox::query()->whereKey($ready->id)->toBase()->update(['created_at' => $now->subMinutes(2)]);

    $backoff = SignalInbox::query()->create([
        'tracked_property_id' => $property->id,
        'consent_basis' => 'anonymous',
        'ingestion_source' => 'browser',
        'idempotency_key' => 'health-backoff-1',
        'payload' => [],
        'status' => 'pending',
        'available_at' => $now->addMinutes(5),
        'occurred_at' => $now->subMinute(),
    ]);
    SignalInbox::query()->whereKey($backoff->id)->toBase()->update(['created_at' => $now->subMinute()]);

    $recent = SignalInbox::query()->create([
        'tracked_property_id' => $property->id,
        'consent_basis' => 'anonymous',
        'ingestion_source' => 'browser',
        'idempotency_key' => 'health-processed-recent',
        'payload' => null,
        'status' => 'processed',
        'available_at' => $now->subHour(),
        'processed_at' => $now->subHour(),
        'occurred_at' => $now->subHour(),
    ]);
    SignalInbox::query()->whereKey($recent->id)->toBase()->update(['created_at' => $now->subHour()->subSeconds(15)]);

    $old = SignalInbox::query()->create([
        'tracked_property_id' => $property->id,
        'consent_basis' => 'anonymous',
        'ingestion_source' => 'browser',
        'idempotency_key' => 'health-processed-old',
        'payload' => null,
        'status' => 'processed',
        'available_at' => $now->subDays(3),
        'processed_at' => $now->subDays(3),
        'occurred_at' => $now->subDays(3),
    ]);
    SignalInbox::query()->whereKey($old->id)->toBase()->update(['created_at' => $now->subDays(3)->subSeconds(10)]);

    $eventWork = SignalProjectionWork::query()->create([
        'tracked_property_id' => $property->id,
        'occurred_at' => $now->subMinutes(10),
        'work_kind' => SignalProjectionWork::KIND_EVENT,
    ]);
    SignalProjectionWork::query()->whereKey($eventWork->id)->toBase()->update(['created_at' => $now->subMinutes(5)]);

    $rebuildWork = SignalProjectionWork::query()->create([
        'tracked_property_id' => $property->id,
        'occurred_at' => $now->subMinutes(10),
        'work_kind' => SignalProjectionWork::KIND_REBUILD,
    ]);
    SignalProjectionWork::query()->whereKey($rebuildWork->id)->toBase()->update(['created_at' => $now->subMinutes(2)]);

    SignalHourlyMetric::query()->create([
        'tracked_property_id' => $property->id,
        'hour_start' => $now->startOfHour(),
    ]);
    SignalDailyMetric::query()->create([
        'tracked_property_id' => $property->id,
        'date' => $now->toDateString(),
    ]);

    SignalEvent::query()->create([
        'tracked_property_id' => $property->id,
        'consent_basis' => 'anonymous',
        'event_name' => 'page_view',
        'event_category' => 'page_view',
        'occurred_at' => $now->subDays(120),
    ]);
    SignalEvent::query()->create([
        'tracked_property_id' => $property->id,
        'consent_basis' => 'anonymous',
        'event_name' => 'page_view',
        'event_category' => 'page_view',
        'occurred_at' => $now->subDay(),
    ]);

    $health = app(ReadIngestionHealth::class);
    $nonExact = $health->snapshot($property->id, exact: false);
    $exact = $health->snapshot($property->id, exact: true);

    expect($nonExact['pending'])->toBe(2)
        ->and($nonExact['processed'])->toBe(1)
        ->and($nonExact['processed_in_window'])->toBe(1)
        ->and($nonExact['retained_events'])->toBe(2)
        ->and($nonExact['retained_events_approximate'])->toBeInt()
        ->and($nonExact['retained_events_is_approximate'])->toBeFalse()
        ->and($nonExact['expired_events_count'])->toBe(1)
        ->and($nonExact['stage_lag']['inbox_ready_count'])->toBe(1)
        ->and($nonExact['stage_lag']['inbox_backoff_count'])->toBe(1)
        ->and($nonExact['stage_lag']['inbox_oldest_ready_seconds'])->toBeGreaterThanOrEqual(100)
        ->and($nonExact['stage_lag']['projection_event_pending'])->toBe(1)
        ->and($nonExact['stage_lag']['projection_rebuild_pending'])->toBe(1)
        ->and($nonExact['stage_lag']['projection_oldest_pending_seconds'])->toBeGreaterThanOrEqual(250)
        ->and($nonExact['stage_lag']['hourly_freshness_seconds'])->toBeInt()
        ->and($nonExact['stage_lag']['daily_freshness_seconds'])->toBeInt();

    expect($exact['processed'])->toBe(2)
        ->and($exact['processed_in_window'])->toBe(1)
        ->and($exact['retained_events'])->toBe(2)
        ->and($exact['retained_events_is_approximate'])->toBeFalse();

    $this->artisan('signals:health', ['--property' => $property->id, '--exact' => true])
        ->assertSuccessful()
        ->expectsOutputToContain('"processed":2')
        ->expectsOutputToContain('"stage_lag"');
});
