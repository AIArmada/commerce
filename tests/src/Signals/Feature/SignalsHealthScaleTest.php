<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Queries\ReadIngestionHealth;
use AIArmada\Signals\Features\Reporting\Models\SignalDailyMetric;
use AIArmada\Signals\Features\Reporting\Models\SignalHourlyMetric;
use AIArmada\Signals\Features\Reporting\Models\SignalProjectionWork;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(SignalsTestCase::class);

it('reports windowed receipt counts, all-retained quarantined count, stage_lag breakdown, bounded retained count, and expired backlog', function (): void {
    config()->set('signals.retention.days.events', 90);
    $now = CarbonImmutable::now();

    $property = TrackedProperty::query()->create([
        'name' => 'Health Scale Property',
        'slug' => 'health-scale-property',
        'write_key' => 'wk-health-scale-property',
    ]);

    $makeReceipt = static function (array $attributes) use ($property): SignalInbox {
        return SignalInbox::query()->create([
            'tracked_property_id' => $property->id,
            'consent_basis' => 'anonymous',
            'ingestion_source' => 'browser',
            'payload' => [],
            ...$attributes,
        ]);
    };

    $ready = $makeReceipt([
        'idempotency_key' => 'health-ready-1',
        'status' => 'pending',
        'available_at' => $now->subMinutes(2),
        'occurred_at' => $now->subMinutes(2),
    ]);
    SignalInbox::query()->whereKey($ready->id)->toBase()->update(['created_at' => $now->subMinutes(2)]);

    $backoff = $makeReceipt([
        'idempotency_key' => 'health-backoff-1',
        'status' => 'pending',
        'available_at' => $now->addMinutes(5),
        'occurred_at' => $now->subMinute(),
    ]);
    SignalInbox::query()->whereKey($backoff->id)->toBase()->update(['created_at' => $now->subMinute()]);

    $recent = $makeReceipt([
        'idempotency_key' => 'health-processed-recent',
        'payload' => null,
        'status' => 'processed',
        'available_at' => $now->subHour(),
        'processed_at' => $now->subHour(),
        'occurred_at' => $now->subHour(),
    ]);
    SignalInbox::query()->whereKey($recent->id)->toBase()->update(['created_at' => $now->subHour()->subSeconds(15)]);

    $old = $makeReceipt([
        'idempotency_key' => 'health-processed-old',
        'payload' => null,
        'status' => 'processed',
        'available_at' => $now->subDays(3),
        'processed_at' => $now->subDays(3),
        'occurred_at' => $now->subDays(3),
    ]);
    SignalInbox::query()->whereKey($old->id)->toBase()->update(['created_at' => $now->subDays(3)->subSeconds(10)]);

    $quarantined = $makeReceipt([
        'idempotency_key' => 'health-quarantined-old',
        'payload' => null,
        'status' => 'quarantined',
        'available_at' => $now->subDays(3),
        'processed_at' => $now->subDays(3),
        'occurred_at' => $now->subDays(3),
        'failure_code' => 'policy_violation',
    ]);
    SignalInbox::query()->whereKey($quarantined->id)->toBase()->update(['created_at' => $now->subDays(3)]);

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

    $snapshot = app(ReadIngestionHealth::class)->snapshot($property->id);

    expect($snapshot['pending'])->toBe(2)
        ->and($snapshot['processed_24h'])->toBe(1)
        ->and($snapshot['discarded_24h'])->toBe(0)
        ->and($snapshot['quarantined'])->toBe(1)
        ->and($snapshot['retained_events_count'])->toBe(2)
        ->and($snapshot['retained_events_is_capped'])->toBeFalse()
        ->and($snapshot['retained_events_is_approximate'])->toBeFalse()
        ->and($snapshot['expired_events_count'])->toBe(1)
        ->and($snapshot['expired_events_is_capped'])->toBeFalse()
        ->and($snapshot['stage_lag']['inbox_ready_count'])->toBe(1)
        ->and($snapshot['stage_lag']['inbox_backoff_count'])->toBe(1)
        ->and($snapshot['stage_lag']['inbox_oldest_ready_seconds'])->toBeGreaterThanOrEqual(100)
        ->and($snapshot['stage_lag']['projection_event_pending'])->toBe(1)
        ->and($snapshot['stage_lag']['projection_rebuild_pending'])->toBe(1)
        ->and($snapshot['stage_lag']['projection_oldest_pending_seconds'])->toBeGreaterThanOrEqual(250)
        ->and($snapshot['stage_lag']['hourly_freshness_seconds'])->toBeInt()
        ->and($snapshot['stage_lag']['daily_freshness_seconds'])->toBeInt()
        ->and($snapshot)->not->toHaveKeys(['processed', 'discarded', 'attempts', 'max_processing_seconds', 'retained_events', 'retained_events_approximate']);

    $this->artisan('signals:health', ['--property' => $property->id])
        ->assertSuccessful()
        ->expectsOutputToContain('"processed_24h":1')
        ->expectsOutputToContain('"stage_lag"');
});

it('never returns table-wide retained estimates to an owner-scoped caller', function (): void {
    $ownerOneProperty = TrackedProperty::query()->create([
        'name' => 'Health Owner One',
        'slug' => 'health-owner-one',
        'write_key' => 'wk-health-owner-one',
    ]);
    $otherUser = User::query()->create([
        'name' => 'Other Owner',
        'email' => 'health-other-' . Str::random(8) . '@example.com',
        'password' => 'secret',
    ]);
    $ownerTwoProperty = TrackedProperty::query()->create([
        'name' => 'Health Owner Two',
        'slug' => 'health-owner-two',
        'write_key' => 'wk-health-owner-two',
    ]);

    $makeEvent = static function (TrackedProperty $property, string $key, bool $foreignOwner = false) use ($otherUser): void {
        $event = SignalEvent::query()->create([
            'tracked_property_id' => $property->id,
            'consent_basis' => 'anonymous',
            'event_name' => 'page_view',
            'event_category' => 'page_view',
            'occurred_at' => CarbonImmutable::now()->subHour(),
        ]);
        DB::table('signal_events')->where('id', $event->id)->update([
            'idempotency_key' => $key,
            ...($foreignOwner ? [
                'owner_type' => $otherUser->getMorphClass(),
                'owner_id' => $otherUser->getKey(),
            ] : []),
        ]);
    };

    $makeEvent($ownerOneProperty, 'owner-one-event');
    $makeEvent($ownerTwoProperty, 'owner-two-event-1', foreignOwner: true);
    $makeEvent($ownerTwoProperty, 'owner-two-event-2', foreignOwner: true);

    $snapshot = app(ReadIngestionHealth::class)->snapshot();

    expect($snapshot['retained_events_count'])->toBe(1)
        ->and($snapshot['retained_events_is_approximate'])->toBeFalse()
        ->and($snapshot['retained_events_is_capped'])->toBeFalse();
});
