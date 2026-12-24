<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\Signals\Features\Ingestion\Actions\IngestSignalEvent;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Actions\PruneSignalTelemetry;
use AIArmada\Signals\Features\Ingestion\Api\ConsentBasis;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Reporting\Actions\ProcessSignalProjections;
use AIArmada\Signals\Features\Reporting\Api\InvalidatePropertyExports;
use AIArmada\Signals\Support\RetentionPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(SignalsTestCase::class);

function prunePackProperty(string $slug): TrackedProperty
{
    return TrackedProperty::query()->create([
        'name' => 'Prune Pack ' . $slug,
        'slug' => $slug,
        'write_key' => 'wk-' . $slug,
    ]);
}

it('creates the P0 scale pack additive indexes', function (): void {
    $projectionTable = (string) config('signals.database.tables.projection_work', 'signal_projection_work');
    $eventsTable = (string) config('signals.database.tables.events', 'signal_events');
    $inboxTable = (string) config('signals.database.tables.inbox', 'signal_inbox');

    expect(Schema::hasIndex($projectionTable, 'signal_projection_work_prop_occurred_idx'))->toBeTrue()
        ->and(Schema::hasIndex($eventsTable, 'signal_events_non_anonymized_idx'))->toBeTrue()
        ->and(Schema::hasIndex($inboxTable, 'signal_inbox_processed_discarded_idx'))->toBeTrue();
});

it('splits inbox retention for processed and discarded receipts while keeping quarantined receipts on events retention', function (): void {
    config()->set('signals.retention.days.events', 90);
    config()->set('signals.retention.days.inbox_processed', 14);

    $property = prunePackProperty('split-inbox');
    $now = CarbonImmutable::now();

    expect(RetentionPolicy::inboxProcessedDays($property->owner_type, $property->owner_id, $property->settings))->toBe(14);

    config()->set('signals.retention.days.inbox_processed', 120);
    expect(RetentionPolicy::inboxProcessedDays($property->owner_type, $property->owner_id, $property->settings))->toBe(90);

    config()->set('signals.retention.days.inbox_processed', 14);

    $makeReceipt = static function (string $status, int $daysAgo, string $key) use ($property, $now): SignalInbox {
        return SignalInbox::query()->create([
            'tracked_property_id' => $property->id,
            'consent_basis' => 'anonymous',
            'ingestion_source' => 'browser',
            'idempotency_key' => $key,
            'payload' => null,
            'status' => $status,
            'available_at' => $now->subDays($daysAgo),
            'processed_at' => $now->subDays($daysAgo),
            'occurred_at' => $now->subDays($daysAgo),
        ]);
    };

    $oldProcessed = $makeReceipt('processed', 20, 'split-processed-old');
    $freshProcessed = $makeReceipt('processed', 5, 'split-processed-fresh');
    $oldDiscarded = $makeReceipt('discarded', 20, 'split-discarded-old');
    $midQuarantined = $makeReceipt('quarantined', 20, 'split-quarantined-mid');
    $oldQuarantined = $makeReceipt('quarantined', 100, 'split-quarantined-old');

    $result = app(PruneSignalTelemetry::class)->runDrain(
        batchSize: 100,
        maxSeconds: 0,
        maxBatches: 0,
        sleepMs: 0,
        onlyStages: ['inbox'],
    );

    expect($result['counts']['inbox'])->toBe(3)
        ->and($result['has_more'])->toBeFalse()
        ->and(SignalInbox::query()->whereKey($oldProcessed->id)->exists())->toBeFalse()
        ->and(SignalInbox::query()->whereKey($oldDiscarded->id)->exists())->toBeFalse()
        ->and(SignalInbox::query()->whereKey($oldQuarantined->id)->exists())->toBeFalse()
        ->and(SignalInbox::query()->whereKey($freshProcessed->id)->exists())->toBeTrue()
        ->and(SignalInbox::query()->whereKey($midQuarantined->id)->exists())->toBeTrue();
});

it('batches anonymization into set-based updates writing each event row once with full parity', function (): void {
    config()->set('signals.retention.days.events', 90);
    config()->set('signals.retention.days.sessions', 180);
    config()->set('signals.retention.days.anonymize_raw', 30);
    config()->set('signals.integrations.browser.heatmaps.enabled', true);

    $property = prunePackProperty('batched-anon');
    $token = app(ManageSignalConsent::class)->grant($property->id, 'batched-anon-sub', ['analytics', 'marketing', 'experience_recording'], CarbonImmutable::now()->addDay());
    $old = CarbonImmutable::now()->subDays(45);

    $ingest = app(IngestSignalEvent::class);

    $mutatedIds = [];

    for ($i = 0; $i < 6; $i++) {
        $event = $ingest->handle($property, [
            'event_name' => 'custom.test_mutated',
            'consent_token' => $token,
            'session_identifier' => 'sess-batch-anon',
            'idempotency_key' => 'mutated-' . $i,
            'occurred_at' => $old->addSeconds($i)->toIso8601String(),
            'utm_source' => 'newsletter',
            'properties' => [
                'title' => 'Item ' . $i,
                'affiliate_code' => 'AFF' . $i,
            ],
        ], trusted: false);
        $mutatedIds[] = $event->id;
    }

    $unchangedEvent = $ingest->handle($property, [
        'event_name' => 'custom.test_clean',
        'consent_token' => $token,
        'session_identifier' => 'sess-batch-anon',
        'idempotency_key' => 'clean-1',
        'occurred_at' => $old->addSeconds(10)->toIso8601String(),
        'properties' => ['title' => 'Keep me'],
    ], trusted: false);

    $nullPropsEvent = $ingest->handle($property, [
        'event_name' => 'page_view',
        'consent_token' => $token,
        'session_identifier' => 'sess-batch-anon',
        'idempotency_key' => 'null-props-1',
        'occurred_at' => $old->addSeconds(11)->toIso8601String(),
    ], trusted: false);

    $heatmapEvent = $ingest->handle($property, [
        'event_name' => 'custom.engagement.heatmap_click',
        'consent_token' => $token,
        'session_identifier' => 'sess-batch-anon',
        'idempotency_key' => 'heatmap-1',
        'occurred_at' => $old->addSeconds(12)->toIso8601String(),
        'properties' => [
            'heatmap_cell' => 12,
            'viewport_class' => 'desktop',
            'page_version' => 'v1',
        ],
    ], trusted: false);

    app(ProcessSignalProjections::class)->run();

    $invalidations = Mockery::mock(InvalidatePropertyExports::class);
    $invalidations->shouldReceive('invalidate')->once()->with($property->id);
    app()->instance(InvalidatePropertyExports::class, $invalidations);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $result = app(PruneSignalTelemetry::class)->runDrain(
        batchSize: 500,
        maxSeconds: 0,
        maxBatches: 0,
        sleepMs: 0,
        onlyStages: ['anonymize'],
    );
    $updateQueries = array_values(array_filter(
        DB::getQueryLog(),
        static fn (array $entry): bool => preg_match('/^\s*update\s+/i', (string) $entry['query']) === 1
            && str_contains((string) $entry['query'], 'signal_events'),
    ));
    DB::disableQueryLog();

    expect($result['counts']['anonymize'])->toBe(10)
        ->and($updateQueries)->toHaveCount(3);

    $mutated = SignalEvent::query()->whereKey($mutatedIds[0])->sole();
    expect($mutated->consent_basis)->toBe(ConsentBasis::Anonymized->value)
        ->and($mutated->consent_id)->toBeNull()
        ->and($mutated->source)->toBeNull()
        ->and($mutated->properties)->toBe(['title' => 'Item 0'])
        ->and($mutated->property_types)->toBe(['title' => 'string'])
        ->and($mutated->marketing_property_keys)->toBeNull();

    $unchanged = SignalEvent::query()->whereKey($unchangedEvent->id)->sole();
    expect($unchanged->consent_basis)->toBe(ConsentBasis::Anonymized->value)
        ->and($unchanged->properties)->toBe(['title' => 'Keep me']);

    $nullProps = SignalEvent::query()->whereKey($nullPropsEvent->id)->sole();
    expect($nullProps->consent_basis)->toBe(ConsentBasis::Anonymized->value)
        ->and($nullProps->properties)->toBeNull();

    $heatmap = SignalEvent::query()->whereKey($heatmapEvent->id)->sole();
    expect($heatmap->consent_basis)->toBe(ConsentBasis::Anonymized->value)
        ->and($heatmap->properties)->toBeNull()
        ->and($heatmap->property_types)->toBeNull();
});

it('supports drain mode flags, max_batches, stage filtering, and json output', function (): void {
    $property = prunePackProperty('drain-cli');
    $old = CarbonImmutable::now()->subDays(120);

    for ($i = 0; $i < 5; $i++) {
        SignalEvent::query()->create([
            'tracked_property_id' => $property->id,
            'consent_basis' => 'anonymous',
            'event_name' => 'page_view',
            'event_category' => 'page_view',
            'occurred_at' => $old->addMinutes($i),
        ]);
    }

    $this->artisan('signals:prune', [
        '--batch' => 2,
        '--until-empty' => true,
        '--max-batches' => 1,
        '--sleep-ms' => 0,
        '--only' => 'events',
        '--json' => true,
    ])->assertSuccessful()
        ->expectsOutputToContain('"has_more":true');

    expect(SignalEvent::query()->where('tracked_property_id', $property->id)->count())->toBe(3);

    $this->artisan('signals:prune', [
        '--batch' => 10,
        '--until-empty' => true,
        '--sleep-ms' => 0,
        '--only' => 'events',
        '--json' => true,
    ])->assertSuccessful()
        ->expectsOutputToContain('"has_more":false');

    expect(SignalEvent::query()->where('tracked_property_id', $property->id)->count())->toBe(0);
});

it('round-robins multiple properties and advances raw_pruned_before once per property in drain mode', function (): void {
    $a = prunePackProperty('rr-a');
    $b = prunePackProperty('rr-b');
    $old = CarbonImmutable::now()->subDays(120);

    foreach ([$a, $b] as $property) {
        for ($i = 0; $i < 3; $i++) {
            SignalEvent::query()->create([
                'tracked_property_id' => $property->id,
                'consent_basis' => 'anonymous',
                'event_name' => 'page_view',
                'event_category' => 'page_view',
                'occurred_at' => $old->addMinutes($i),
            ]);
        }
    }

    DB::flushQueryLog();
    DB::enableQueryLog();
    $result = app(PruneSignalTelemetry::class)->runDrain(
        batchSize: 1,
        maxSeconds: 0,
        maxBatches: 0,
        sleepMs: 0,
        onlyStages: ['events'],
    );
    $forUpdateLocks = array_values(array_filter(
        DB::getQueryLog(),
        static fn (array $entry): bool => str_contains(mb_strtolower((string) $entry['query']), 'signal_tracked_properties')
            && str_contains(mb_strtolower((string) $entry['query']), 'for update'),
    ));
    DB::disableQueryLog();

    expect($result['counts']['events'])->toBe(6)
        ->and($result['has_more'])->toBeFalse()
        ->and($forUpdateLocks)->toHaveCount(2)
        ->and(SignalEvent::query()->whereIn('tracked_property_id', [$a->id, $b->id])->count())->toBe(0);
});

it('invalidates exports once per property across multiple drain batches and rejects unknown stages', function (): void {
    config()->set('signals.retention.days.events', 90);
    config()->set('signals.retention.days.sessions', 180);
    config()->set('signals.retention.days.anonymize_raw', 30);

    $property = prunePackProperty('multi-batch-invalidation');
    $token = app(ManageSignalConsent::class)->grant($property->id, 'multi-batch-sub', ['analytics'], CarbonImmutable::now()->addDay());
    $old = CarbonImmutable::now()->subDays(45);

    for ($i = 0; $i < 3; $i++) {
        app(IngestSignalEvent::class)->handle($property, [
            'event_name' => 'page_view',
            'consent_token' => $token,
            'session_identifier' => 'sess-multi-' . $i,
            'idempotency_key' => 'multi-' . $i,
            'occurred_at' => $old->addMinutes($i)->toIso8601String(),
        ], trusted: false);
    }

    app(ProcessSignalProjections::class)->run();

    $invalidations = Mockery::mock(InvalidatePropertyExports::class);
    $invalidations->shouldReceive('invalidate')->once()->with($property->id);
    app()->instance(InvalidatePropertyExports::class, $invalidations);

    $result = app(PruneSignalTelemetry::class)->runDrain(
        batchSize: 1,
        maxSeconds: 0,
        maxBatches: 0,
        sleepMs: 0,
        onlyStages: ['anonymize'],
    );

    expect($result['counts']['anonymize'])->toBe(6)
        ->and($result['has_more'])->toBeFalse();

    $this->artisan('signals:prune', ['--only' => 'bogus_stage'])
        ->assertFailed();
});
