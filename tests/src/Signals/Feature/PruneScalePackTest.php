<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\Signals\Features\Ingestion\Actions\IngestSignalEvent;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Actions\PruneSignalTelemetry;
use AIArmada\Signals\Features\Ingestion\Api\ConsentBasis;
use AIArmada\Signals\Features\Ingestion\Api\PageSnapshotStatus;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\SignalPageSnapshot;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Reporting\Actions\ProcessSignalProjections;
use AIArmada\Signals\Features\Reporting\Api\InvalidatePropertyExports;
use AIArmada\Signals\Features\Reporting\Api\PruneRollups;
use AIArmada\Signals\Support\RetentionPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

uses(SignalsTestCase::class);

function prunePackProperty(string $slug): TrackedProperty
{
    return TrackedProperty::query()->create([
        'name' => 'Prune Pack ' . $slug,
        'slug' => $slug,
        'write_key' => 'wk-' . $slug,
    ]);
}

it('creates the scale pack indexes in the base migrations', function (): void {
    $projectionTable = (string) config('signals.database.tables.projection_work', 'signal_projection_work');
    $eventsTable = (string) config('signals.database.tables.events', 'signal_events');
    $inboxTable = (string) config('signals.database.tables.inbox', 'signal_inbox');

    expect(Schema::hasIndex($projectionTable, 'signal_projection_work_prop_occurred_idx'))->toBeTrue()
        ->and(Schema::hasIndex($projectionTable, 'signal_projection_work_prop_session_idx'))->toBeTrue()
        ->and(Schema::hasIndex($eventsTable, 'signal_events_non_anonymized_idx'))->toBeTrue()
        ->and(Schema::hasIndex($inboxTable, 'signal_inbox_processed_discarded_idx'))->toBeTrue()
        ->and(Schema::hasIndex($inboxTable, 'signal_inbox_quarantined_idx'))->toBeTrue()
        ->and(Schema::hasIndex($inboxTable, 'signal_inbox_owner_processed_idx'))->toBeTrue()
        ->and(Schema::hasIndex($inboxTable, 'signal_inbox_owner_quarantined_idx'))->toBeTrue()
        ->and(Schema::hasIndex($inboxTable, 'signal_inbox_processed_idx'))->toBeFalse();
});

it('splits inbox retention for processed and discarded receipts while keeping quarantined receipts on events retention', function (): void {
    config()->set('signals.retention.days.events', 90);
    config()->set('signals.retention.days.inbox_processed', 14);

    $property = prunePackProperty('split-inbox');
    $now = CarbonImmutable::now();

    expect(RetentionPolicy::inboxProcessedDays($property->owner_type, $property->owner_id, $property->settings))->toBe(14);

    expect(RetentionPolicy::inboxProcessedDays(null, null, ['retention' => ['inbox_processed' => 3, 'events' => 90]]))->toBe(3);

    config()->set('signals.retention.days.inbox_processed', 120);
    expect(fn () => RetentionPolicy::inboxProcessedDays($property->owner_type, $property->owner_id, $property->settings))
        ->toThrow(InvalidArgumentException::class);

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

    $result = app(PruneSignalTelemetry::class)->run(
        batchSize: 100,
        deadlineNs: null,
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
    config()->set('signals.integrations.browser.heatmaps.pages', [[
        'property' => $property->slug,
        'origin' => 'https://storefront.example',
        'path' => '/',
        'page_version' => 'home-v1',
    ]]);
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
        'event_name' => 'custom.engagement.heatmap.point',
        'consent_token' => $token,
        'session_identifier' => 'sess-batch-anon',
        'idempotency_key' => 'heatmap-1',
        'occurred_at' => $old->addSeconds(12)->toIso8601String(),
        'path' => '/',
        'properties' => [
            'page_version' => 'home-v1',
            'viewport_bucket' => 'desktop',
            'viewport_width' => 1200,
            'viewport_height' => 800,
            'document_width' => 1200,
            'document_height' => 1800,
            'scroll_x' => 0,
            'scroll_y' => 900,
            'x_bp' => 5000,
            'y_bp' => 5000,
            'view_id' => (string) Str::uuid(),
            'rage' => false,
            'dead' => false,
        ],
    ], trusted: false);

    app(ProcessSignalProjections::class)->run();

    $invalidations = Mockery::mock(InvalidatePropertyExports::class);
    $invalidations->shouldReceive('invalidate')->once()->with($property->id);
    app()->instance(InvalidatePropertyExports::class, $invalidations);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $result = app(PruneSignalTelemetry::class)->run(
        batchSize: 500,
        deadlineNs: null,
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
        '--max-batches' => 1,
        '--sleep-ms' => 0,
        '--only' => 'events',
        '--json' => true,
    ])->assertSuccessful()
        ->expectsOutputToContain('"has_more":true');

    expect(SignalEvent::query()->where('tracked_property_id', $property->id)->count())->toBe(3);

    $this->artisan('signals:prune', [
        '--batch' => 10,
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
    $result = app(PruneSignalTelemetry::class)->run(
        batchSize: 1,
        deadlineNs: null,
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

    $result = app(PruneSignalTelemetry::class)->run(
        batchSize: 1,
        deadlineNs: null,
        maxBatches: 0,
        sleepMs: 0,
        onlyStages: ['anonymize'],
    );

    expect($result['counts']['anonymize'])->toBe(6)
        ->and($result['has_more'])->toBeFalse();

    $this->artisan('signals:prune', ['--only' => 'bogus_stage'])
        ->assertFailed();
});

it('prunes sessions orphaned by the events drain within the same run', function (): void {
    config()->set('signals.retention.days.events', 90);
    config()->set('signals.retention.days.sessions', 180);
    config()->set('signals.retention.days.anonymize_raw', null);

    $property = prunePackProperty('orphan-sessions');
    $token = app(ManageSignalConsent::class)->grant($property->id, 'orphan-sub', ['analytics'], CarbonImmutable::now()->addDay());
    $started = CarbonImmutable::now()->subDays(200);

    for ($i = 0; $i < 2; $i++) {
        app(IngestSignalEvent::class)->handle($property, [
            'event_name' => 'page_view',
            'consent_token' => $token,
            'session_identifier' => 'sess-orphan',
            'session_started_at' => $started->toIso8601String(),
            'idempotency_key' => 'orphan-' . $i,
            'occurred_at' => $started->addMinutes($i)->toIso8601String(),
        ], trusted: false);
    }

    app(ProcessSignalProjections::class)->run();

    $result = app(PruneSignalTelemetry::class)->run(
        batchSize: 1,
        deadlineNs: null,
        maxBatches: 0,
        sleepMs: 0,
        onlyStages: ['events', 'sessions'],
    );

    expect($result['counts']['events'] ?? 0)->toBe(2)
        ->and($result['counts']['sessions'] ?? 0)->toBe(1)
        ->and($result['has_more'])->toBeFalse()
        ->and(SignalEvent::query()->where('tracked_property_id', $property->id)->count())->toBe(0)
        ->and(SignalSession::query()->where('tracked_property_id', $property->id)->count())->toBe(0);
});

it('anonymizes events whose properties strip entirely to null via the batched update', function (): void {
    config()->set('signals.retention.days.events', 90);
    config()->set('signals.retention.days.sessions', 180);
    config()->set('signals.retention.days.anonymize_raw', 30);

    $property = prunePackProperty('strip-null');
    $token = app(ManageSignalConsent::class)->grant($property->id, 'strip-null-sub', ['analytics', 'marketing'], CarbonImmutable::now()->addDay());
    $old = CarbonImmutable::now()->subDays(45);

    $event = app(IngestSignalEvent::class)->handle($property, [
        'event_name' => 'custom.test_strip_only',
        'consent_token' => $token,
        'session_identifier' => 'sess-strip-null',
        'idempotency_key' => 'strip-null-1',
        'occurred_at' => $old->toIso8601String(),
        'utm_source' => 'newsletter',
        'properties' => ['affiliate_code' => 'AFFX'],
    ], trusted: false);

    app(ProcessSignalProjections::class)->run();
    app(PruneSignalTelemetry::class)->run(batchSize: 500, deadlineNs: null, onlyStages: ['anonymize']);

    $stored = SignalEvent::query()->whereKey($event->id)->sole();
    expect($stored->consent_basis)->toBe(ConsentBasis::Anonymized->value)
        ->and($stored->properties)->toBeNull()
        ->and($stored->property_types)->toBeNull();
});

it('scopes batched anonymization to the owning property rows', function (): void {
    config()->set('signals.retention.days.events', 90);
    config()->set('signals.retention.days.sessions', 180);
    config()->set('signals.retention.days.anonymize_raw', 30);

    $oldProperty = prunePackProperty('anon-scope-old');
    $freshProperty = prunePackProperty('anon-scope-fresh');
    $now = CarbonImmutable::now();

    $ingest = static function (TrackedProperty $property, string $subject, CarbonImmutable $at, string $key) use ($now): SignalEvent {
        $token = app(ManageSignalConsent::class)->grant($property->id, $subject, ['analytics', 'marketing'], $now->addDay());

        return app(IngestSignalEvent::class)->handle($property, [
            'event_name' => 'custom.test_scope',
            'consent_token' => $token,
            'session_identifier' => 'sess-' . $key,
            'idempotency_key' => $key,
            'occurred_at' => $at->toIso8601String(),
            'utm_source' => 'newsletter',
            'properties' => ['title' => 'Keep', 'affiliate_code' => 'AFF1'],
        ], trusted: false);
    };

    $oldEvent = $ingest($oldProperty, 'scope-old-sub', $now->subDays(45), 'scope-old-1');
    $freshEvent = $ingest($freshProperty, 'scope-fresh-sub', $now->subDays(5), 'scope-fresh-1');

    app(ProcessSignalProjections::class)->run();
    app(PruneSignalTelemetry::class)->run(batchSize: 500, deadlineNs: null, onlyStages: ['anonymize']);

    expect(SignalEvent::query()->whereKey($oldEvent->id)->sole()->consent_basis)->toBe(ConsentBasis::Anonymized->value)
        ->and(SignalEvent::query()->whereKey($freshEvent->id)->sole()->consent_basis)->toBe(ConsentBasis::Consent->value)
        ->and(SignalEvent::query()->whereKey($freshEvent->id)->sole()->properties)->toBe(['title' => 'Keep', 'affiliate_code' => 'AFF1']);
});

it('invalidates exports once when a later stage throws during drain', function (): void {
    config()->set('signals.retention.days.events', 90);
    config()->set('signals.retention.days.sessions', 180);
    config()->set('signals.retention.days.anonymize_raw', 30);

    $property = prunePackProperty('invalidate-throws');
    $token = app(ManageSignalConsent::class)->grant($property->id, 'invalidate-sub', ['analytics'], CarbonImmutable::now()->addDay());

    app(IngestSignalEvent::class)->handle($property, [
        'event_name' => 'page_view',
        'consent_token' => $token,
        'session_identifier' => 'sess-invalidate',
        'idempotency_key' => 'invalidate-1',
        'occurred_at' => CarbonImmutable::now()->subDays(45)->toIso8601String(),
    ], trusted: false);

    app(ProcessSignalProjections::class)->run();

    $invalidations = Mockery::mock(InvalidatePropertyExports::class);
    $invalidations->shouldReceive('invalidate')->once()->with($property->id);
    app()->instance(InvalidatePropertyExports::class, $invalidations);

    $rollups = Mockery::mock(PruneRollups::class);
    $rollups->shouldReceive('hasPendingBefore')->andReturnFalse();
    $rollups->shouldReceive('prune')->once()->andThrow(new RuntimeException('boom'));
    app()->instance(PruneRollups::class, $rollups);

    expect(fn () => app(PruneSignalTelemetry::class)->run(batchSize: 500, deadlineNs: null, onlyStages: ['anonymize', 'rollups']))
        ->toThrow(RuntimeException::class);
});

it('drains owners with more than ten properties without looping forever', function (): void {
    $old = CarbonImmutable::now()->subDays(120);
    $propertyIds = [];

    for ($i = 1; $i <= 11; $i++) {
        $property = prunePackProperty('many-props-' . $i);
        $propertyIds[] = $property->id;
        SignalEvent::query()->create([
            'tracked_property_id' => $property->id,
            'consent_basis' => 'anonymous',
            'event_name' => 'page_view',
            'event_category' => 'page_view',
            'occurred_at' => $old,
        ]);
    }

    $this->artisan('signals:prune', [
        '--batch' => 1,
        '--sleep-ms' => 0,
        '--only' => 'events',
        '--json' => true,
    ])->assertSuccessful()
        ->expectsOutputToContain('"has_more":false')
        ->expectsOutputToContain('"total":11');

    expect(SignalEvent::query()->whereIn('tracked_property_id', $propertyIds)->count())->toBe(0);
});

it('slices prune budgets by distinct owners, not by property count', function (): void {
    $old = CarbonImmutable::now()->subDays(120);

    $ownerOneProperties = [];
    for ($i = 1; $i <= 3; $i++) {
        $property = prunePackProperty('slice-owner-one-' . $i);
        $ownerOneProperties[] = $property->id;
        SignalEvent::query()->create([
            'tracked_property_id' => $property->id,
            'consent_basis' => 'anonymous',
            'event_name' => 'page_view',
            'event_category' => 'page_view',
            'occurred_at' => $old,
        ]);
    }

    $otherUser = User::query()->create([
        'name' => 'Slice Owner Two',
        'email' => 'slice-owner-two@example.com',
        'password' => 'secret',
    ]);
    $ownerTwoProperty = prunePackProperty('slice-owner-two');
    $ownerTwoEvent = SignalEvent::query()->create([
        'tracked_property_id' => $ownerTwoProperty->id,
        'consent_basis' => 'anonymous',
        'event_name' => 'page_view',
        'event_category' => 'page_view',
        'occurred_at' => $old,
    ]);
    DB::table('signal_tracked_properties')->where('id', $ownerTwoProperty->id)->update([
        'owner_type' => $otherUser->getMorphClass(),
        'owner_id' => $otherUser->getKey(),
    ]);
    DB::table('signal_events')->where('id', $ownerTwoEvent->id)->update([
        'owner_type' => $otherUser->getMorphClass(),
        'owner_id' => $otherUser->getKey(),
    ]);

    app()->forgetInstance(OwnerResolverInterface::class);

    $this->artisan('signals:prune', [
        '--batch' => 1,
        '--max-batches' => 4,
        '--sleep-ms' => 0,
        '--only' => 'events',
        '--json' => true,
    ])->assertSuccessful()
        ->expectsOutputToContain('"total":3');

    expect(DB::table('signal_events')->whereIn('tracked_property_id', $ownerOneProperties)->count())->toBe(1)
        ->and(DB::table('signal_events')->where('id', $ownerTwoEvent->id)->exists())->toBeFalse();
});

it('resolves prune batch and sleep defaults from config when options are omitted', function (): void {
    config()->set('signals.retention.prune.batch_size', 2);
    config()->set('signals.retention.prune.sleep_ms', 0);

    $property = prunePackProperty('config-defaults');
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
        '--max-batches' => 1,
        '--only' => 'events',
        '--json' => true,
    ])->assertSuccessful()
        ->expectsOutputToContain('"has_more":true');

    expect(SignalEvent::query()->where('tracked_property_id', $property->id)->count())->toBe(3);
});

it('does not expire page snapshots when only consents is selected and accepts page_snapshots stage', function (): void {
    config()->set('signals.retention.days.page_snapshots', 90);

    $property = prunePackProperty('page-snapshots-stage');
    $old = CarbonImmutable::now()->subDays(120);
    $snapshot = SignalPageSnapshot::query()->create([
        'tracked_property_id' => $property->id,
        'owner_type' => $property->owner_type,
        'owner_id' => $property->owner_id,
        'path' => '/',
        'page_version' => 'home-v1',
        'viewport_bucket' => 'desktop',
        'viewport_width' => 1440,
        'viewport_height' => 900,
        'status' => PageSnapshotStatus::Ready,
        'requested_at' => $old,
        'captured_at' => $old,
        'expires_at' => $old->addDays(90),
    ]);

    $consentsOnly = app(PruneSignalTelemetry::class)->run(batchSize: 100, deadlineNs: null, maxBatches: 0, sleepMs: 0, onlyStages: ['consents']);

    expect($consentsOnly['counts'])->not->toHaveKey('page_snapshots')
        ->and(SignalPageSnapshot::query()->findOrFail($snapshot->id)->status)->toBe(PageSnapshotStatus::Ready);

    $this->artisan('signals:prune', ['--only' => 'page_snapshots', '--json' => true])->assertSuccessful();

    expect(SignalPageSnapshot::query()->findOrFail($snapshot->id)->status)->toBe(PageSnapshotStatus::Deleting);
});
