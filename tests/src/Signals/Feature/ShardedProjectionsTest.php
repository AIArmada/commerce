<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\Signals\Features\Ingestion\Actions\AcceptSignalInbox;
use AIArmada\Signals\Features\Ingestion\Actions\IngestSignalEvent;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Actions\ProcessSignalInbox;
use AIArmada\Signals\Features\Ingestion\Api\ConsentTokenResolver;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Support\RequestConsentTokenResolver;
use AIArmada\Signals\Features\Reporting\Actions\AggregateDailyMetrics;
use AIArmada\Signals\Features\Reporting\Actions\AppendProjectionWork;
use AIArmada\Signals\Features\Reporting\Actions\ProcessSignalProjections;
use AIArmada\Signals\Features\Reporting\Models\SignalDailyActor;
use AIArmada\Signals\Features\Reporting\Models\SignalDailyMetric;
use AIArmada\Signals\Features\Reporting\Models\SignalHourlyActor;
use AIArmada\Signals\Features\Reporting\Models\SignalHourlyMetric;
use AIArmada\Signals\Features\Reporting\Models\SignalProjectionWork;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

uses(SignalsTestCase::class);

function findTwoSessionsOnDistinctShards(string $propertyId): array
{
    $firstStart = CarbonImmutable::parse('2026-12-01T10:00:00Z');
    $firstShard = SignalProjectionWork::shardIdFor($propertyId, $firstStart, 'unused-1');

    for ($minutes = 1; $minutes < 500; $minutes++) {
        $candidate = $firstStart->addMinutes($minutes);
        $shard = SignalProjectionWork::shardIdFor($propertyId, $candidate, 'unused-2');

        if ($shard !== $firstShard) {
            return [
                ['started_at' => $firstStart, 'shard' => $firstShard],
                ['started_at' => $candidate, 'shard' => $shard],
            ];
        }
    }

    throw new RuntimeException('Could not find two session start timestamps on distinct shards.');
}

function projectionSnapshot(string $propertyId): array
{
    return [
        'daily' => SignalDailyMetric::query()->where('tracked_property_id', $propertyId)->orderBy('date')->get()
            ->map(static fn (SignalDailyMetric $row): array => [
                'date' => $row->date->toDateString(),
                'unique_identities' => $row->unique_identities,
                'unique_visitors' => $row->unique_visitors,
                'unlinked_visitors' => $row->unlinked_visitors,
                'sessions' => $row->sessions,
                'bounced_sessions' => $row->bounced_sessions,
                'page_views' => $row->page_views,
                'screen_views' => $row->screen_views,
                'events' => $row->events,
                'conversions' => $row->conversions,
                'converted_visitors' => $row->converted_visitors,
                'unlinked_converted_visitors' => $row->unlinked_converted_visitors,
                'active_duration_milliseconds' => $row->active_duration_milliseconds,
                'revenue_minor' => $row->revenue_minor,
                'refunded_minor' => $row->refunded_minor,
            ])->all(),
        'hourly' => SignalHourlyMetric::query()->where('tracked_property_id', $propertyId)->orderBy('hour_start')->get()
            ->map(static fn (SignalHourlyMetric $row): array => [
                'hour_start' => $row->hour_start->utc()->toIso8601String(),
                'unique_identities' => $row->unique_identities,
                'unique_visitors' => $row->unique_visitors,
                'unlinked_visitors' => $row->unlinked_visitors,
                'sessions' => $row->sessions,
                'bounced_sessions' => $row->bounced_sessions,
                'page_views' => $row->page_views,
                'screen_views' => $row->screen_views,
                'events' => $row->events,
                'conversions' => $row->conversions,
                'converted_visitors' => $row->converted_visitors,
                'unlinked_converted_visitors' => $row->unlinked_converted_visitors,
                'active_duration_milliseconds' => $row->active_duration_milliseconds,
                'revenue_minor' => $row->revenue_minor,
                'refunded_minor' => $row->refunded_minor,
            ])->all(),
    ];
}

it('has shard_id column and shard-ready index on projection work table', function (): void {
    $table = (new SignalProjectionWork)->getTable();

    expect(Schema::hasColumn($table, 'shard_id'))->toBeTrue()
        ->and(Schema::hasIndex($table, 'signal_projection_shard_ready_idx'))->toBeTrue()
        ->and(SignalProjectionWork::PROJECTION_SHARDS)->toBe(16);
});

it('populates shard_id in 0..15 stably per property and session_started_at including rebuild rows', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Shard Keys', 'slug' => 'shard-keys', 'timezone' => 'UTC', 'currency' => 'MYR']);
    $append = app(AppendProjectionWork::class);
    $sessionStart = CarbonImmutable::parse('2026-12-01T12:00:00Z');
    $firstId = (string) Str::uuid7();
    $secondId = (string) Str::uuid7();
    $noSessionId = (string) Str::uuid7();
    $rebuildId = (string) Str::uuid7();

    $append->appendBatch([
        [
            'eventId' => $firstId,
            'propertyId' => $property->id,
            'ownerType' => $property->owner_type,
            'ownerId' => $property->owner_id,
            'occurredAt' => $sessionStart,
            'sessionStartedAt' => $sessionStart,
            'sessionDelta' => 1,
            'bouncedDelta' => 1,
        ],
        [
            'eventId' => $secondId,
            'propertyId' => $property->id,
            'ownerType' => $property->owner_type,
            'ownerId' => $property->owner_id,
            'occurredAt' => $sessionStart->addSeconds(20),
            'sessionStartedAt' => $sessionStart,
            'sessionDelta' => 0,
            'bouncedDelta' => -1,
        ],
        [
            'eventId' => $noSessionId,
            'propertyId' => $property->id,
            'ownerType' => $property->owner_type,
            'ownerId' => $property->owner_id,
            'occurredAt' => $sessionStart,
            'sessionStartedAt' => null,
            'sessionDelta' => 0,
            'bouncedDelta' => 0,
        ],
        [
            'eventId' => $rebuildId,
            'propertyId' => $property->id,
            'ownerType' => $property->owner_type,
            'ownerId' => $property->owner_id,
            'occurredAt' => $sessionStart,
            'sessionStartedAt' => null,
            'sessionDelta' => 0,
            'bouncedDelta' => 0,
            'workKind' => SignalProjectionWork::KIND_REBUILD,
        ],
    ]);

    $first = SignalProjectionWork::query()->findOrFail($firstId);
    $second = SignalProjectionWork::query()->findOrFail($secondId);
    $noSession = SignalProjectionWork::query()->findOrFail($noSessionId);
    $rebuild = SignalProjectionWork::query()->findOrFail($rebuildId);

    $expectedSessionShard = SignalProjectionWork::shardIdFor($property->id, $sessionStart, $firstId);

    expect($first->shard_id)->toBe($expectedSessionShard)
        ->and($second->shard_id)->toBe($expectedSessionShard)
        ->and($first->shard_id)->toBeGreaterThanOrEqual(0)
        ->and($first->shard_id)->toBeLessThan(SignalProjectionWork::PROJECTION_SHARDS)
        ->and($noSession->shard_id)->toBe(SignalProjectionWork::shardIdFor($property->id, null, $noSessionId))
        ->and($rebuild->shard_id)->toBe(SignalProjectionWork::shardIdFor($property->id, null, $rebuildId));
});

it('produces identical daily and hourly metrics across interleaved shard-filtered runs and full rebuild', function (): void {
    $propertyA = TrackedProperty::query()->create(['name' => 'Sharded Property', 'slug' => 'sharded-property', 'timezone' => 'UTC', 'currency' => 'MYR']);
    $propertyB = TrackedProperty::query()->create(['name' => 'Single Run Property', 'slug' => 'single-run-property', 'timezone' => 'UTC', 'currency' => 'MYR']);
    [$sessionOne, $sessionTwo] = findTwoSessionsOnDistinctShards($propertyA->id);

    $ingest = app(IngestSignalEvent::class);
    $processor = app(ProcessSignalProjections::class);

    $seedEvents = static function (TrackedProperty $property) use ($ingest, $sessionOne, $sessionTwo): void {
        $ingest->handle($property, [
            'event_name' => 'page_view',
            'event_category' => 'page_view',
            'session_identifier' => 'sess-one',
            'session_started_at' => $sessionOne['started_at']->toIso8601String(),
            'anonymous_id' => 'visitor-one',
            'idempotency_key' => 's1-e1',
            'occurred_at' => $sessionOne['started_at']->toIso8601String(),
        ], false);
        $ingest->handle($property, [
            'event_name' => 'page_view',
            'event_category' => 'page_view',
            'session_identifier' => 'sess-two',
            'session_started_at' => $sessionTwo['started_at']->toIso8601String(),
            'anonymous_id' => 'visitor-two',
            'idempotency_key' => 's2-e1',
            'occurred_at' => $sessionTwo['started_at']->toIso8601String(),
        ], false);
        $ingest->handle($property, [
            'event_name' => 'page_view',
            'event_category' => 'page_view',
            'session_identifier' => 'sess-one',
            'session_started_at' => $sessionOne['started_at']->toIso8601String(),
            'anonymous_id' => 'visitor-one',
            'idempotency_key' => 's1-e2',
            'occurred_at' => $sessionOne['started_at']->addSeconds(15)->toIso8601String(),
        ], false);
        $ingest->handle($property, [
            'event_name' => 'order.paid',
            'event_category' => 'conversion',
            'session_identifier' => 'sess-two',
            'session_started_at' => $sessionTwo['started_at']->toIso8601String(),
            'anonymous_id' => 'visitor-two',
            'idempotency_key' => 's2-e2',
            'transaction_id' => 'txn-s2-' . $property->id,
            'revenue_minor' => 2500,
            'currency' => 'MYR',
            'occurred_at' => $sessionTwo['started_at']->addSeconds(30)->toIso8601String(),
        ], true);
    };

    $seedEvents($propertyA);

    // Interleaved shard-filtered processing for propertyA
    $firstRun = $processor->run(limit: 1, shard: $sessionOne['shard']);
    $secondRun = $processor->run(limit: 1, shard: $sessionTwo['shard']);
    $thirdRun = $processor->run(limit: 50, shard: $sessionOne['shard']);
    $fourthRun = $processor->run(limit: 50, shard: $sessionTwo['shard']);

    expect($firstRun['processed'] + $secondRun['processed'] + $thirdRun['processed'] + $fourthRun['processed'])->toBe(4)
        ->and(SignalProjectionWork::query()->where('tracked_property_id', $propertyA->id)->count())->toBe(0);

    // Single processor run for propertyB (seeded only after the shard-filtered
    // passes, which drain every property on their shard)
    $seedEvents($propertyB);
    $single = $processor->run(limit: 5000);
    expect($single['processed'])->toBe(4);

    $shardedSnapshot = projectionSnapshot($propertyA->id);
    $singleSnapshot = projectionSnapshot($propertyB->id);

    expect($shardedSnapshot)->toBe($singleSnapshot)
        ->and($shardedSnapshot['daily'][0]['sessions'])->toBe(2)
        ->and($shardedSnapshot['daily'][0]['bounced_sessions'])->toBe(0)
        ->and($shardedSnapshot['daily'][0]['events'])->toBe(4)
        ->and($shardedSnapshot['daily'][0]['conversions'])->toBe(1)
        ->and($shardedSnapshot['daily'][0]['revenue_minor'])->toBe(2500);

    // Rebuild after sharded incremental yields identical metrics
    $aggregator = app(AggregateDailyMetrics::class);
    $aggregator->aggregateForDate($sessionOne['started_at'], $propertyA->id);
    $aggregator->aggregateForHour($sessionOne['started_at'], $propertyA->id);

    expect(projectionSnapshot($propertyA->id))->toBe($shardedSnapshot);
});

it('skips a locked shard without counting rows as processed while still draining other shards', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Contended Shards', 'slug' => 'contended-shards', 'timezone' => 'UTC', 'currency' => 'MYR']);
    [$sessionOne, $sessionTwo] = findTwoSessionsOnDistinctShards($property->id);
    $ingest = app(IngestSignalEvent::class);

    $ingest->handle($property, [
        'event_name' => 'page_view',
        'event_category' => 'page_view',
        'session_identifier' => 'lock-s1',
        'session_started_at' => $sessionOne['started_at']->toIso8601String(),
        'anonymous_id' => 'lock-v1',
        'idempotency_key' => 'lock-e1',
        'occurred_at' => $sessionOne['started_at']->toIso8601String(),
    ], false);
    $ingest->handle($property, [
        'event_name' => 'page_view',
        'event_category' => 'page_view',
        'session_identifier' => 'lock-s2',
        'session_started_at' => $sessionTwo['started_at']->toIso8601String(),
        'anonymous_id' => 'lock-v2',
        'idempotency_key' => 'lock-e2',
        'occurred_at' => $sessionTwo['started_at']->toIso8601String(),
    ], false);

    $config = DB::connection()->getConfig();
    $dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s', $config['host'], $config['port'], $config['database']);
    $blocker = new PDO($dsn, (string) $config['username'], (string) ($config['password'] ?? ''), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);

    try {
        $blocker->beginTransaction();
        $stmt = $blocker->prepare("SELECT pg_advisory_xact_lock(hashtextextended('signals:projection:' || CAST(? AS text) || ':shard:' || CAST(? AS text), 0))");
        $stmt->execute([$property->id, $sessionOne['shard']]);

        $processor = app(ProcessSignalProjections::class);

        // Targeting the locked shard processes 0
        expect($processor->run(shard: $sessionOne['shard'])['processed'])->toBe(0)
            ->and(SignalProjectionWork::query()->where('tracked_property_id', $property->id)->count())->toBe(2);

        // Running across all shards skips locked shardOne and processes unlocked shardTwo
        expect($processor->run()['processed'])->toBe(1)
            ->and(SignalProjectionWork::query()->where('tracked_property_id', $property->id)->where('shard_id', $sessionOne['shard'])->count())->toBe(1)
            ->and(SignalProjectionWork::query()->where('tracked_property_id', $property->id)->where('shard_id', $sessionTwo['shard'])->count())->toBe(0);

        $blocker->rollBack();

        // Once released, shardOne drains cleanly
        expect($processor->run(shard: $sessionOne['shard'])['processed'])->toBe(1)
            ->and(SignalProjectionWork::query()->where('tracked_property_id', $property->id)->count())->toBe(0);
    } finally {
        if ($blocker->inTransaction()) {
            $blocker->rollBack();
        }
    }
});

it('skips projection work for zero-delta heatmap events across direct and inbox ingestion', function (): void {
    app()->bind(ConsentTokenResolver::class, RequestConsentTokenResolver::class);
    config()->set('signals.integrations.browser.heatmaps.enabled', true);

    $property = TrackedProperty::query()->create(['name' => 'Heatmap Skip', 'slug' => 'heatmap-skip', 'timezone' => 'UTC', 'currency' => 'MYR']);
    $token = app(ManageSignalConsent::class)->grant($property->id, 'hm-subject', ['analytics', 'experience_recording'], CarbonImmutable::now()->addDay());
    $now = CarbonImmutable::parse('2026-12-01T14:00:00Z');
    $ingest = app(IngestSignalEvent::class);

    // Direct: heatmap event creating a new session (sessionDelta = 1) MUST enqueue projection work
    $first = $ingest->handle($property, [
        'event_name' => 'custom.engagement.heatmap_click',
        'event_category' => 'engagement',
        'session_identifier' => 'hm-direct-session',
        'session_started_at' => $now->toIso8601String(),
        'anonymous_id' => 'hm-direct-visitor',
        'consent_token' => $token,
        'idempotency_key' => 'hm-direct-1',
        'occurred_at' => $now->toIso8601String(),
        'properties' => ['heatmap_cell' => 12, 'viewport_class' => 'desktop', 'page_version' => 'v1'],
    ], false);

    // Direct: second heatmap event un-bounces the session (bouncedDelta = -1) so MUST enqueue projection work
    $second = $ingest->handle($property, [
        'event_name' => 'custom.engagement.heatmap_scroll',
        'event_category' => 'engagement',
        'session_identifier' => 'hm-direct-session',
        'session_started_at' => $now->toIso8601String(),
        'anonymous_id' => 'hm-direct-visitor',
        'consent_token' => $token,
        'idempotency_key' => 'hm-direct-2',
        'occurred_at' => $now->addSeconds(5)->toIso8601String(),
        'properties' => ['depth_percent' => 50, 'viewport_class' => 'desktop', 'page_version' => 'v1'],
    ], false);

    // Direct: third heatmap event with zero deltas MUST NOT enqueue projection work
    $third = $ingest->handle($property, [
        'event_name' => 'custom.engagement.heatmap_scroll',
        'event_category' => 'engagement',
        'session_identifier' => 'hm-direct-session',
        'session_started_at' => $now->toIso8601String(),
        'anonymous_id' => 'hm-direct-visitor',
        'consent_token' => $token,
        'idempotency_key' => 'hm-direct-3',
        'occurred_at' => $now->addSeconds(8)->toIso8601String(),
        'properties' => ['depth_percent' => 75, 'viewport_class' => 'desktop', 'page_version' => 'v1'],
    ], false);

    // Direct: non-heatmap zero-delta event MUST still enqueue projection work
    $fourth = $ingest->handle($property, [
        'event_name' => 'custom.engagement.active',
        'event_category' => 'engagement',
        'session_identifier' => 'hm-direct-session',
        'session_started_at' => $now->toIso8601String(),
        'anonymous_id' => 'hm-direct-visitor',
        'consent_token' => $token,
        'idempotency_key' => 'hm-direct-4',
        'occurred_at' => $now->addSeconds(10)->toIso8601String(),
    ], false);

    expect(SignalProjectionWork::query()->whereKey($first->id)->exists())->toBeTrue()
        ->and(SignalProjectionWork::query()->whereKey($second->id)->exists())->toBeTrue()
        ->and(SignalProjectionWork::query()->whereKey($third->id)->exists())->toBeFalse()
        ->and(SignalProjectionWork::query()->whereKey($fourth->id)->exists())->toBeTrue();

    // Inbox: heatmap creating session -> enqueues; un-bounce -> enqueues; zero-delta heatmap -> skipped; zero-delta non-heatmap -> enqueues
    $accept = app(AcceptSignalInbox::class);
    $r1 = $accept->accept($property, [
        'event_name' => 'custom.engagement.heatmap_click',
        'event_category' => 'engagement',
        'session_identifier' => 'hm-inbox-session',
        'session_started_at' => $now->toIso8601String(),
        'anonymous_id' => 'hm-inbox-visitor',
        'consent_token' => $token,
        'idempotency_key' => 'hm-inbox-1',
        'occurred_at' => $now->toIso8601String(),
        'properties' => ['heatmap_cell' => 3, 'viewport_class' => 'desktop', 'page_version' => 'v1'],
    ], false);
    $r2 = $accept->accept($property, [
        'event_name' => 'custom.engagement.heatmap_click',
        'event_category' => 'engagement',
        'session_identifier' => 'hm-inbox-session',
        'session_started_at' => $now->toIso8601String(),
        'anonymous_id' => 'hm-inbox-visitor',
        'consent_token' => $token,
        'idempotency_key' => 'hm-inbox-2',
        'occurred_at' => $now->addSeconds(3)->toIso8601String(),
        'properties' => ['heatmap_cell' => 4, 'viewport_class' => 'desktop', 'page_version' => 'v1'],
    ], false);
    $r3 = $accept->accept($property, [
        'event_name' => 'custom.engagement.heatmap_click',
        'event_category' => 'engagement',
        'session_identifier' => 'hm-inbox-session',
        'session_started_at' => $now->toIso8601String(),
        'anonymous_id' => 'hm-inbox-visitor',
        'consent_token' => $token,
        'idempotency_key' => 'hm-inbox-3',
        'occurred_at' => $now->addSeconds(5)->toIso8601String(),
        'properties' => ['heatmap_cell' => 5, 'viewport_class' => 'desktop', 'page_version' => 'v1'],
    ], false);
    $r4 = $accept->accept($property, [
        'event_name' => 'custom.engagement.active',
        'event_category' => 'engagement',
        'session_identifier' => 'hm-inbox-session',
        'session_started_at' => $now->toIso8601String(),
        'anonymous_id' => 'hm-inbox-visitor',
        'consent_token' => $token,
        'idempotency_key' => 'hm-inbox-4',
        'occurred_at' => $now->addSeconds(6)->toIso8601String(),
    ], false);

    expect(app(ProcessSignalInbox::class)->run()['processed'])->toBe(4);

    $e1 = SignalInbox::query()->findOrFail($r1['receipt_id'])->event_id;
    $e2 = SignalInbox::query()->findOrFail($r2['receipt_id'])->event_id;
    $e3 = SignalInbox::query()->findOrFail($r3['receipt_id'])->event_id;
    $e4 = SignalInbox::query()->findOrFail($r4['receipt_id'])->event_id;

    expect(SignalProjectionWork::query()->whereKey($e1)->exists())->toBeTrue()
        ->and(SignalProjectionWork::query()->whereKey($e2)->exists())->toBeTrue()
        ->and(SignalProjectionWork::query()->whereKey($e3)->exists())->toBeFalse()
        ->and(SignalProjectionWork::query()->whereKey($e4)->exists())->toBeTrue();
});

it('validates shard option and supports config-driven limit and deadline loop in process-projections command', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Cmd Test', 'slug' => 'cmd-test', 'timezone' => 'UTC', 'currency' => 'MYR']);
    $ingest = app(IngestSignalEvent::class);

    foreach (range(1, 3) as $index) {
        $ingest->handle($property, [
            'event_name' => 'custom.cmd',
            'idempotency_key' => 'cmd-' . $index,
            'occurred_at' => CarbonImmutable::parse('2026-12-01T10:00:00Z')->addSeconds($index)->toIso8601String(),
        ], false);
    }

    expect(Artisan::call('signals:process-projections', ['--shard' => 16]))->toBe(1);
    expect(Artisan::call('signals:process-projections', ['--shard' => -1]))->toBe(1);
    expect(Artisan::call('signals:process-projections', ['--shard' => 'abc']))->toBe(1);

    // Single pass with --limit=1 processes exactly 1 row
    expect(Artisan::call('signals:process-projections', ['--limit' => 1, '--max-seconds' => 0]))->toBe(0);
    expect(SignalProjectionWork::query()->where('tracked_property_id', $property->id)->count())->toBe(2);

    // Deadline loop with --limit=1 and --max-seconds=5 drains remaining 2 rows across repeated passes
    expect(Artisan::call('signals:process-projections', ['--limit' => 1, '--max-seconds' => 5]))->toBe(0);
    expect(SignalProjectionWork::query()->where('tracked_property_id', $property->id)->count())->toBe(0)
        ->and(SignalDailyMetric::query()->where('tracked_property_id', $property->id)->sole()->events)->toBe(3);
});

it('canonical-sorts actors and clamps actor_batch_size configuration', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Actor Sort', 'slug' => 'actor-sort', 'timezone' => 'UTC', 'currency' => 'MYR']);
    config()->set('signals.reporting.projections.actor_batch_size', 10);

    $ingest = app(IngestSignalEvent::class);
    $base = CarbonImmutable::parse('2026-12-01T10:00:00Z');

    foreach (['zeta', 'alpha', 'middle'] as $idx => $visitor) {
        $ingest->handle($property, [
            'event_name' => 'page_view',
            'event_category' => 'page_view',
            'session_identifier' => 'sess-' . $visitor,
            'session_started_at' => $base->toIso8601String(),
            'anonymous_id' => 'vis-' . $visitor,
            'idempotency_key' => 'actor-sort-' . $idx,
            'occurred_at' => $base->addSeconds($idx)->toIso8601String(),
        ], false);
    }

    $queries = [];
    DB::listen(static function ($query) use (&$queries): void {
        if (str_contains($query->sql, 'INSERT INTO') && str_contains($query->sql, 'signal_daily_actors')) {
            $queries[] = $query->bindings;
        }
    });

    expect(app(ProcessSignalProjections::class)->run()['processed'])->toBe(3)
        ->and(SignalDailyActor::query()->where('tracked_property_id', $property->id)->count())->toBe(3)
        ->and(SignalHourlyActor::query()->where('tracked_property_id', $property->id)->count())->toBe(3)
        ->and($queries)->toHaveCount(1);

    // Extract actor_id values (7th column, index 6 of each 10-binding tuple) and confirm ascending sort
    $actorIds = [];
    for ($offset = 0; $offset < count($queries[0]); $offset += 10) {
        $actorIds[] = $queries[0][$offset + 6];
    }

    $sorted = $actorIds;
    sort($sorted);
    expect($actorIds)->toBe($sorted);
});
