<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Features\Alerts\Actions\EvaluateIngestedEvent;
use AIArmada\Signals\Features\Alerts\EntryPoints\Jobs\EvaluateSignalAlertsForEvent;
use AIArmada\Signals\Features\Alerts\Models\SignalAlertRule;
use AIArmada\Signals\Features\Alerts\Queries\SignalAlertEvaluator;
use AIArmada\Signals\Features\Alerts\Support\AlertEvaluationGate;
use AIArmada\Signals\Features\Ingestion\Api\AnalyticsQuery;
use AIArmada\Signals\Features\Ingestion\Api\EventMetric;
use AIArmada\Signals\Features\Ingestion\Api\EventMetricQuery;
use AIArmada\Signals\Features\Ingestion\Api\SubjectExplorerRead;
use AIArmada\Signals\Features\Ingestion\Extensions\AcquisitionReportService;
use AIArmada\Signals\Features\Ingestion\Extensions\ConversionFunnelReportService;
use AIArmada\Signals\Features\Ingestion\Extensions\DevicesReportService;
use AIArmada\Signals\Features\Ingestion\Extensions\JourneyReportService;
use AIArmada\Signals\Features\Ingestion\Extensions\LiveActivityReportService;
use AIArmada\Signals\Features\Ingestion\Extensions\RetentionReportService;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalIdentity;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Reporting\Api\DashboardRead;
use AIArmada\Signals\Features\Reporting\Api\ReportConfiguration;
use AIArmada\Signals\Features\Reporting\Models\SavedSignalReport;
use AIArmada\Signals\Features\Reporting\Models\SignalSegment;
use AIArmada\Signals\Support\ReportStatementTimeout;
use AIArmada\Signals\Support\SavedSignalReportDefinition;
use Carbon\CarbonImmutable;
use Illuminate\Cache\Events\RetrievingKey;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon as IlluminateCarbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

uses(SignalsTestCase::class);

function w4bProperty(string $slug, string $timezone = 'UTC'): TrackedProperty
{
    return TrackedProperty::query()->create([
        'name' => 'W4B ' . $slug,
        'slug' => $slug,
        'write_key' => $slug,
        'timezone' => $timezone,
        'currency' => 'MYR',
        'is_active' => true,
    ]);
}

function w4bEvent(TrackedProperty $property, string $name, string $category, ?array $properties = null, int $revenue = 0, ?CarbonImmutable $at = null, ?SignalIdentity $identity = null, ?SignalSession $session = null): SignalEvent
{
    return SignalEvent::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'signal_identity_id' => $identity?->id,
        'signal_session_id' => $session?->id,
        'occurred_at' => $at ?? CarbonImmutable::now()->subMinutes(5),
        'event_name' => $name,
        'event_category' => $category,
        'properties' => $properties,
        'revenue_minor' => $revenue,
        'currency' => 'MYR',
    ]);
}

function w4bMetric(TrackedProperty $property, string $metricKey, array $filters, ?string $currency = 'MYR'): float
{
    return app(EventMetricQuery::class)->value(new EventMetric(
        metricKey: $metricKey,
        trackedPropertyId: $property->id,
        timeframeMinutes: 1440,
        eventFilters: $filters,
        revenueCurrency: $currency,
        until: CarbonImmutable::now(),
    ));
}

function w4bFilter(string $key, string $operator, mixed $value): array
{
    return ['properties' => [['key' => $key, 'operator' => $operator, 'value' => $value]]];
}

it('matches PHP property filter semantics in SQL across types and operators', function (): void {
    $property = w4bProperty('w4b-alert-parity');
    w4bEvent($property, 'w4b.metric', 'conversion', ['amount' => 10, 'label' => 'hello %_world', 'flag' => true], 500);
    w4bEvent($property, 'w4b.metric', 'page_view', ['amount' => 10.0, 'label' => 'hello world', 'flag' => false]);
    w4bEvent($property, 'w4b.metric', 'page_view', ['amount' => '20', 'label' => 'other']);
    w4bEvent($property, 'w4b.metric', 'page_view', ['amount' => 'abc', 'label' => '100% match', 'flag' => null]);
    w4bEvent($property, 'w4b.metric', 'page_view', ['label' => 'hello%_x']);
    w4bEvent($property, 'w4b.metric', 'page_view', ['amount' => 30, 'label' => 'plain'], 700);

    expect(w4bMetric($property, 'events', w4bFilter('amount', 'in', [10])))->toBe(2.0)
        ->and(w4bMetric($property, 'events', w4bFilter('amount', 'in', [10.0])))->toBe(2.0)
        ->and(w4bMetric($property, 'events', w4bFilter('amount', 'in', ['20'])))->toBe(1.0)
        ->and(w4bMetric($property, 'events', w4bFilter('flag', 'in', [true])))->toBe(1.0)
        ->and(w4bMetric($property, 'events', w4bFilter('amount', 'gt', 15)))->toBe(2.0)
        ->and(w4bMetric($property, 'events', w4bFilter('amount', 'lte', 10)))->toBe(2.0)
        ->and(w4bMetric($property, 'events', w4bFilter('amount', 'gte', '20')))->toBe(2.0)
        ->and(w4bMetric($property, 'events', w4bFilter('amount', 'lt', 20)))->toBe(2.0)
        ->and(w4bMetric($property, 'events', w4bFilter('amount', 'not_eq', 10)))->toBe(4.0)
        ->and(w4bMetric($property, 'events', w4bFilter('amount', 'eq', 10)))->toBe(2.0)
        ->and(w4bMetric($property, 'events', w4bFilter('label', 'eq', 'hello world')))->toBe(1.0)
        ->and(w4bMetric($property, 'events', w4bFilter('label', 'contains', '%_')))->toBe(2.0)
        ->and(w4bMetric($property, 'events', w4bFilter('label', 'contains', '100%')))->toBe(1.0)
        ->and(w4bMetric($property, 'events', w4bFilter('flag', 'eq', null)))->toBe(4.0)
        ->and(w4bMetric($property, 'events', w4bFilter('flag', 'not_eq', true)))->toBe(5.0)
        ->and(w4bMetric($property, 'events', w4bFilter('missing', 'eq', null)))->toBe(6.0)
        ->and(w4bMetric($property, 'property_sum:amount', []))->toBe(50.0)
        ->and(w4bMetric($property, 'property_avg:amount', []))->toBe(50.0 / 3)
        ->and(w4bMetric($property, 'property_min:amount', []))->toBe(10.0)
        ->and(w4bMetric($property, 'property_max:amount', []))->toBe(30.0)
        ->and(w4bMetric($property, 'revenue_minor', w4bFilter('amount', 'gt', 15)))->toBe(700.0)
        ->and(w4bMetric($property, 'conversion_rate', w4bFilter('label', 'contains', 'hello')))->toBe(33.33)
        ->and(w4bMetric($property, 'page_views', w4bFilter('flag', 'not_eq', true)))->toBe(5.0)
        ->and(w4bMetric($property, 'conversions', w4bFilter('flag', 'not_eq', true)))->toBe(0.0);
});

it('computes alert baselines in one bucketed query', function (): void {
    $property = w4bProperty('w4b-alert-bucket');
    $now = CarbonImmutable::now();
    w4bEvent($property, 'w4b.bucket', 'page_view', at: $now->subMinutes(10));
    w4bEvent($property, 'w4b.bucket', 'page_view', at: $now->subMinutes(20));
    w4bEvent($property, 'w4b.bucket', 'page_view', at: $now->subMinutes(70));
    w4bEvent($property, 'w4b.bucket', 'page_view', at: $now->subMinutes(130));
    w4bEvent($property, 'w4b.bucket', 'page_view', at: $now->subMinutes(135));
    w4bEvent($property, 'w4b.bucket', 'page_view', at: $now->subMinutes(140));

    $rule = SignalAlertRule::query()->create([
        'tracked_property_id' => $property->id,
        'name' => 'W4B bucket baseline',
        'slug' => 'w4b-bucket-baseline',
        'metric_key' => 'events',
        'operator' => '>=',
        'threshold' => 50,
        'timeframe_minutes' => 60,
        'cooldown_minutes' => 0,
        'severity' => 'warning',
        'event_filters' => ['comparison_mode' => 'percent_change', 'baseline_windows' => 3],
    ]);

    $bucketQueries = 0;
    DB::listen(static function ($query) use (&$bucketQueries): void {
        if (str_contains($query->sql, 'bucket_index')) {
            $bucketQueries++;
        }
    });

    $result = app(SignalAlertEvaluator::class)->evaluate($rule);

    expect($bucketQueries)->toBe(1)
        ->and($result['matched'])->toBeTrue()
        ->and($result['context']['current_value'])->toBe(2.0)
        ->and($result['context']['baseline_mean'])->toBe(4.0 / 3)
        ->and($result['context']['baseline_windows'])->toBe(3);
});

it('coalesces queued alert jobs and runs a trailing evaluation for mid-evaluation events', function (): void {
    Queue::fake();
    config()->set('signals.features.alerts.evaluate_on_ingest.enabled', true);
    config()->set('signals.features.alerts.evaluate_on_ingest.queue', true);
    $property = w4bProperty('w4b-alert-trailing');
    $owner = OwnerContext::resolve();
    $ownerType = $owner?->getMorphClass();
    $ownerId = $owner !== null ? (string) $owner->getKey() : null;

    app(EvaluateIngestedEvent::class)->afterIngest('event-1', $property->id, $ownerType, $ownerId);
    app(EvaluateIngestedEvent::class)->afterIngest('event-2', $property->id, $ownerType, $ownerId);
    app(EvaluateIngestedEvent::class)->afterIngest('event-3', $property->id, $ownerType, $ownerId);

    Queue::assertPushed(EvaluateSignalAlertsForEvent::class, 1);
    Queue::assertPushed(EvaluateSignalAlertsForEvent::class, static fn (EvaluateSignalAlertsForEvent $job): bool => $job->trackedPropertyId === $property->id);

    $pushedToken = Queue::pushed(EvaluateSignalAlertsForEvent::class)->first()?->dispatchToken;
    AlertEvaluationGate::release($ownerType, $ownerId, $property->id, $pushedToken);
    $token = (string) Str::uuid();
    AlertEvaluationGate::increment($ownerType, $ownerId, $property->id);
    expect(AlertEvaluationGate::tryAcquire($ownerType, $ownerId, $property->id, $token))->toBeTrue();

    $ruleQueries = 0;
    $incremented = false;
    DB::listen(static function ($query) use (&$ruleQueries, &$incremented, $ownerType, $ownerId, $property): void {
        if (! str_contains($query->sql, 'signal_alert_rules')) {
            return;
        }

        $ruleQueries++;

        if (! $incremented) {
            $incremented = true;
            AlertEvaluationGate::increment($ownerType, $ownerId, $property->id);
        }
    });

    $job = new EvaluateSignalAlertsForEvent(
        signalEventId: 'event-1',
        ownerType: $ownerType,
        ownerId: $ownerId,
        ownerIsGlobal: $ownerType === null,
        trackedPropertyId: $property->id,
        dispatchToken: $token,
    );
    $job->handle();

    expect($ruleQueries)->toBeGreaterThanOrEqual(2)
        ->and(AlertEvaluationGate::tryAcquire($ownerType, $ownerId, $property->id, 'probe'))->toBeTrue();
});

it('dispatches a trailing alert evaluation when an increment arrives during gate release', function (): void {
    Queue::fake();
    config()->set('signals.features.alerts.evaluate_on_ingest.enabled', true);
    config()->set('signals.features.alerts.evaluate_on_ingest.queue', true);
    $property = w4bProperty('w4b-alert-release-race');
    $owner = OwnerContext::resolve();
    $ownerType = $owner?->getMorphClass();
    $ownerId = $owner !== null ? (string) $owner->getKey() : null;
    $token = (string) Str::uuid();

    AlertEvaluationGate::increment($ownerType, $ownerId, $property->id);
    expect(AlertEvaluationGate::tryAcquire($ownerType, $ownerId, $property->id, $token))->toBeTrue();

    $generationReads = 0;
    $incremented = false;
    Event::listen(RetrievingKey::class, static function (RetrievingKey $event) use (&$generationReads, &$incremented, $ownerType, $ownerId, $property): void {
        if ($incremented || ! str_contains($event->key, 'signals.alerts.gen.') || ! str_contains($event->key, $property->id)) {
            return;
        }

        $generationReads++;

        if ($generationReads !== 3) {
            return;
        }

        $incremented = true;
        AlertEvaluationGate::increment($ownerType, $ownerId, $property->id);
    });

    $job = new EvaluateSignalAlertsForEvent(
        signalEventId: 'event-release-race',
        ownerType: $ownerType,
        ownerId: $ownerId,
        ownerIsGlobal: $ownerType === null,
        trackedPropertyId: $property->id,
        dispatchToken: $token,
    );
    $job->handle();

    $trailing = Queue::pushed(EvaluateSignalAlertsForEvent::class)->first();

    expect($incremented)->toBeTrue()
        ->and($trailing)->not->toBeNull()
        ->and($trailing->dispatchToken)->not->toBe($token)
        ->and(AlertEvaluationGate::current($ownerType, $ownerId, $property->id))->toBe(2)
        ->and(AlertEvaluationGate::tryAcquire($ownerType, $ownerId, $property->id, 'probe'))->toBeFalse();

    AlertEvaluationGate::release($ownerType, $ownerId, $property->id, $trailing?->dispatchToken);
});

it('only releases the alert evaluation lease owned by the finishing worker', function (): void {
    $property = w4bProperty('w4b-alert-lease-ownership');
    $owner = OwnerContext::resolve();
    $ownerType = $owner?->getMorphClass();
    $ownerId = $owner !== null ? (string) $owner->getKey() : null;

    expect(AlertEvaluationGate::tryAcquire($ownerType, $ownerId, $property->id, 'token-1'))->toBeTrue();

    IlluminateCarbon::setTestNow(IlluminateCarbon::now()->addSeconds(301));

    try {
        expect(AlertEvaluationGate::tryAcquire($ownerType, $ownerId, $property->id, 'token-2'))->toBeTrue();

        AlertEvaluationGate::release($ownerType, $ownerId, $property->id, 'token-1');

        expect(AlertEvaluationGate::tryAcquire($ownerType, $ownerId, $property->id, 'token-3'))->toBeFalse();

        AlertEvaluationGate::release($ownerType, $ownerId, $property->id, 'token-2');

        expect(AlertEvaluationGate::tryAcquire($ownerType, $ownerId, $property->id, 'token-3'))->toBeTrue();
    } finally {
        IlluminateCarbon::setTestNow();
    }

    AlertEvaluationGate::release($ownerType, $ownerId, $property->id, 'token-3');
});

it('enforces report statement timeouts inside an existing transaction without aborting it', function (): void {
    config()->set('signals.reporting.statement_timeout_ms', 50);
    $connection = DB::connection();

    DB::transaction(static function () use ($connection): void {
        $original = (string) $connection->selectOne("SELECT current_setting('statement_timeout') AS value")->value;
        $exception = null;

        try {
            ReportStatementTimeout::run($connection, static fn () => $connection->select('SELECT pg_sleep(0.25)'));
        } catch (QueryException $caught) {
            $exception = $caught;
        }

        expect($exception)->toBeInstanceOf(QueryException::class)
            ->and($exception?->getCode())->toBe('57014')
            ->and((int) $connection->selectOne('SELECT 1 AS value')->value)->toBe(1)
            ->and((string) $connection->selectOne("SELECT current_setting('statement_timeout') AS value")->value)->toBe($original);
    });
});

it('does not weaken a stricter caller report statement timeout', function (): void {
    config()->set('signals.reporting.statement_timeout_ms', 15000);
    $connection = DB::connection();

    DB::transaction(static function () use ($connection): void {
        $connection->statement('SET LOCAL statement_timeout = 40');
        $observed = ReportStatementTimeout::run($connection, static fn (): string => (string) $connection->selectOne("SELECT current_setting('statement_timeout') AS value")->value);

        expect($observed)->toBe('40ms')
            ->and((string) $connection->selectOne("SELECT current_setting('statement_timeout') AS value")->value)->toBe('40ms');
    });
});

it('keeps a stricter caller transaction usable when its report timeout fires', function (): void {
    config()->set('signals.reporting.statement_timeout_ms', 15000);
    $connection = DB::connection();

    DB::transaction(static function () use ($connection): void {
        $connection->statement('SET LOCAL statement_timeout = 40');
        $exception = null;

        try {
            ReportStatementTimeout::run($connection, static fn () => $connection->select('SELECT pg_sleep(0.25)'));
        } catch (QueryException $caught) {
            $exception = $caught;
        }

        expect($exception)->toBeInstanceOf(QueryException::class)
            ->and($exception?->getCode())->toBe('57014')
            ->and((int) $connection->selectOne('SELECT 1 AS ok')->ok)->toBe(1)
            ->and((string) $connection->selectOne("SELECT current_setting('statement_timeout') AS value")->value)->toBe('40ms');
    });
});

it('scopes a looser report statement timeout to the callback and restores the caller timeout', function (): void {
    config()->set('signals.reporting.statement_timeout_ms', 15000);
    $connection = DB::connection();

    DB::transaction(static function () use ($connection): void {
        $connection->statement('SET LOCAL statement_timeout = 30000');
        $observed = ReportStatementTimeout::run($connection, static fn (): string => (string) $connection->selectOne("SELECT current_setting('statement_timeout') AS value")->value);

        expect($observed)->toBe('15s')
            ->and((string) $connection->selectOne("SELECT current_setting('statement_timeout') AS value")->value)->toBe('30s');
    });
});

it('preserves the background export statement timeout budget when explicitly requested', function (): void {
    config()->set('signals.reporting.statement_timeout_ms', 15000);
    $connection = DB::connection();

    DB::transaction(static function () use ($connection): void {
        $connection->statement("SET LOCAL statement_timeout = '30s'");
        $observed = ReportStatementTimeout::run($connection, static fn (): string => (string) $connection->selectOne("SELECT current_setting('statement_timeout') AS value")->value, 30_000);

        expect($observed)->toBe('30s')
            ->and((string) $connection->selectOne("SELECT current_setting('statement_timeout') AS value")->value)->toBe('30s');
    });
});

it('assigns exact forward metric bucket boundaries without epsilon', function (): void {
    DB::statement('ALTER TABLE ' . (new SignalEvent)->getTable() . ' ALTER COLUMN occurred_at TYPE timestamp(6) with time zone');
    $property = w4bProperty('w4b-bucket-boundary');
    $until = CarbonImmutable::parse('2026-03-10 12:00:00.000000', 'UTC');
    w4bEvent($property, 'w4b.boundary', 'page_view', at: $until->subMinutes(60));
    $metric = new EventMetric(
        metricKey: 'events',
        trackedPropertyId: $property->id,
        timeframeMinutes: 60,
        eventFilters: [],
        revenueCurrency: null,
        until: $until,
    );

    expect(app(EventMetricQuery::class)->bucketedValues($metric, 2))->toBe([1.0, 0.0]);

    $beforeBoundary = w4bEvent($property, 'w4b.boundary', 'page_view', at: $until->subMinutes(60));
    DB::table((new SignalEvent)->getTable())
        ->where('id', $beforeBoundary->id)
        ->update(['occurred_at' => $until->subMinutes(60)->subMicrosecond()->format('Y-m-d H:i:s.uP')]);

    expect(app(EventMetricQuery::class)->bucketedValues($metric, 2))->toBe([1.0, 1.0]);
});

it('collapses report summaries to single scans', function (): void {
    $property = w4bProperty('w4b-report-scans');
    $identity = SignalIdentity::query()->create(['consent_basis' => 'anonymous', 'tracked_property_id' => $property->id, 'external_id' => 'w4b-scan-visitor']);
    $session = SignalSession::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'signal_identity_id' => $identity->id,
        'started_at' => CarbonImmutable::parse('2026-03-10 09:00:00'),
        'device_type' => 'desktop',
        'browser' => 'Firefox',
        'os' => 'Linux',
        'device_brand' => 'Example',
        'entry_path' => '/start',
        'exit_path' => '/end',
        'duration_milliseconds' => 2000,
    ]);
    w4bEvent($property, 'page_view', 'page_view', at: CarbonImmutable::parse('2026-03-10 09:05:00'), identity: $identity, session: $session);
    w4bEvent($property, 'conversion.completed', 'conversion', at: CarbonImmutable::parse('2026-03-10 09:10:00'), identity: $identity, session: $session);

    $countQueries = function (callable $callback): array {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $result = $callback();
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        return [$result, $queries];
    };

    [$devices, $deviceQueries] = $countQueries(static fn (): array => app(DevicesReportService::class)->summary($property->id, '2026-03-10', '2026-03-10'));
    [$journey, $journeyQueries] = $countQueries(static fn (): array => app(JourneyReportService::class)->summary($property->id, '2026-03-10', '2026-03-10'));
    [$live, $liveQueries] = $countQueries(static fn (): array => app(LiveActivityReportService::class)->summary($property->id, '2026-03-10', '2026-03-10'));
    [$acquisition, $acquisitionQueries] = $countQueries(static fn (): array => app(AcquisitionReportService::class)->summary($property->id, '2026-03-10', '2026-03-10'));

    $sessionScans = array_filter($deviceQueries, static fn (string $sql): bool => str_contains($sql, 'signal_sessions'));
    $journeyScans = array_filter($journeyQueries, static fn (string $sql): bool => str_contains($sql, 'signal_sessions'));
    $groupingSets = array_filter($acquisitionQueries, static fn (string $sql): bool => str_contains($sql, 'GROUPING SETS'));
    $distinctGroupingSets = array_filter($acquisitionQueries, static fn (string $sql): bool => str_contains($sql, 'GROUPING SETS') && str_contains($sql, 'COUNT(DISTINCT'));

    expect($devices['sessions'])->toBe(1)
        ->and($devices['browsers'])->toBe(1)
        ->and(count($sessionScans))->toBeLessThanOrEqual(2)
        ->and($journey['sessions'])->toBe(1)
        ->and(count($journeyScans))->toBeLessThanOrEqual(2)
        ->and($live['events'])->toBe(2)
        ->and($live['page_views'])->toBe(1)
        ->and($acquisition['attributed_events'])->toBeGreaterThanOrEqual(1)
        ->and(count($groupingSets))->toBe(0)
        ->and(count($distinctGroupingSets))->toBe(0);
});

it('preserves exact unordered funnel counts at ten steps with optional and partial actors', function (): void {
    expect(SavedSignalReportDefinition::MAX_UNORDERED_STEPS)->toBe(10);

    $property = w4bProperty('w4b-funnel-ten');
    $identities = [];

    foreach (range(1, 3) as $index) {
        $identities[$index] = SignalIdentity::query()->create(['consent_basis' => 'anonymous',
            'tracked_property_id' => $property->id,
            'external_id' => 'w4b-funnel-' . $index,
        ]);
    }

    $stepsFor = static function (int $actor): array {
        $base = range(1, 10);

        if ($actor === 2) {
            return [1, 2, 3];
        }

        if ($actor === 3) {
            return array_values(array_diff($base, [5]));
        }

        return array_reverse($base);
    };

    foreach ([1, 2, 3] as $actor) {
        foreach ($stepsFor($actor) as $offset => $step) {
            w4bEvent($property, 'w4b.step' . $step, 'page_view', at: CarbonImmutable::parse('2026-03-10 09:' . mb_str_pad((string) $offset, 2, '0', STR_PAD_LEFT) . ':00'), identity: $identities[$actor]);
        }
    }

    $steps = [];

    foreach (range(1, 10) as $step) {
        $steps[] = ['label' => 'Step ' . $step, 'event_name' => 'w4b.step' . $step, 'optional' => $step === 5];
    }

    $report = SavedSignalReport::query()->create([
        'name' => 'W4B Ten Step Funnel',
        'slug' => 'w4b-funnel-ten',
        'tracked_property_id' => $property->id,
        'report_type' => 'conversion_funnel',
        'settings' => ['funnel_order' => 'unordered', 'funnel_steps' => $steps],
    ]);

    $stages = app(ConversionFunnelReportService::class)->stages($property->id, '2026-03-10', '2026-03-10', null, $report->id);

    expect(array_column($stages, 'count'))->toBe([3, 3, 3, 2, 2, 2, 2, 2, 2, 2])
        ->and(array_column($stages, 'matched_count'))->toBe([3, 3, 3, 2, 1, 2, 2, 2, 2, 2]);
});

it('preserves exact retention windows with set based returns', function (): void {
    $property = w4bProperty('w4b-retention', 'Asia/Kuala_Lumpur');
    $identity = SignalIdentity::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'external_id' => 'w4b-retention-visitor',
        'first_seen_at' => CarbonImmutable::parse('2026-01-01 02:00:00+00'),
        'last_seen_at' => CarbonImmutable::parse('2026-01-08 02:00:00+00'),
    ]);
    w4bEvent($property, 'page_view', 'page_view', at: CarbonImmutable::parse('2026-01-08 02:00:00+00'), identity: $identity);

    $summary = app(RetentionReportService::class)->summary($property->id, '2026-01-01', '2026-01-31');

    expect($summary['identities'])->toBe(1)
        ->and($summary['windows'])->toBe([
            ['days' => 7, 'eligible' => 1, 'retained' => 1, 'retention_rate' => 100.0],
            ['days' => 30, 'eligible' => 1, 'retained' => 0, 'retention_rate' => 0.0],
        ]);
});

it('memoizes report configuration reads within the request', function (): void {
    $segment = SignalSegment::query()->create([
        'name' => 'W4B Memo Segment',
        'slug' => 'w4b-memo-segment',
        'membership_type' => 'event',
        'conditions' => [['field' => 'event_name', 'operator' => 'equals', 'value' => 'page_view']],
    ]);

    $configuration = app(ReportConfiguration::class);
    DB::enableQueryLog();
    DB::flushQueryLog();
    $configuration->segment($segment->id);
    $configuration->segment($segment->id);
    $queries = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();

    $segmentQueries = array_filter($queries, static fn (string $sql): bool => str_contains($sql, 'signal_segments'));

    expect($configuration->segment($segment->id)?->matchType)->toBe('all')
        ->and(count($segmentQueries))->toBe(1);
});

it('serves a warm dashboard telemetry summary while keeping alert counts current', function (): void {
    $property = w4bProperty('w4b-dashboard-warm');
    $connection = DB::connection();
    $transactions = new ReflectionProperty($connection, 'transactions');
    $original = $transactions->getValue($connection);
    $transactions->setValue($connection, 0);

    try {
        $dashboard = app(DashboardRead::class);
        $dashboard->summary($property->id);
        DB::enableQueryLog();
        DB::flushQueryLog();
        $summary = $dashboard->summary($property->id);
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        $telemetryQueries = array_filter($queries, static fn (string $sql): bool => str_contains($sql, 'signal_daily_metrics'));
        $alertQueries = array_values(array_filter(
            $queries,
            static fn (string $sql): bool => str_contains($sql, 'signal_alert_rules') && str_contains($sql, 'signal_alert_logs'),
        ));

        expect($telemetryQueries)->toBe([])
            ->and($alertQueries)->toHaveCount(1)
            ->and($summary)->toHaveKeys(['active_alert_rules', 'unread_alerts']);
    } finally {
        DB::disableQueryLog();
        $transactions->setValue($connection, $original);
    }
});

it('defines the explorer cohort CTE once per paginated query', function (): void {
    $property = w4bProperty('w4b-explorer-cohort');
    $yesterday = CarbonImmutable::now()->subDay();
    $identities = [];

    foreach (['a' => 10, 'b' => 9] as $suffix => $hour) {
        $identity = SignalIdentity::query()->create(['consent_basis' => 'anonymous',
            'tracked_property_id' => $property->id,
            'external_id' => 'w4b-explorer-' . $suffix,
            'first_seen_at' => $yesterday->setHour($hour)->setMinute(0),
            'last_seen_at' => $yesterday->setHour($hour)->setMinute(2),
        ]);
        $identities[$suffix] = $identity;
        w4bEvent($property, 'custom.qualified', 'page_view', at: $yesterday->setHour($hour)->setMinute(0), identity: $identity);
        w4bEvent($property, 'custom.qualified', 'page_view', at: $yesterday->setHour($hour)->setMinute(1), identity: $identity);
        w4bEvent($property, 'custom.outcome', 'conversion', at: $yesterday->setHour($hour)->setMinute(2), identity: $identity);
    }

    $segment = SignalSegment::query()->create([
        'name' => 'W4B Explorer Cohort',
        'slug' => 'w4b-explorer-cohort',
        'membership_type' => 'cohort',
        'lookback_days' => 7,
        'minimum_events' => 2,
        'conditions' => [['field' => 'event_name', 'operator' => 'equals', 'value' => 'custom.qualified']],
    ]);
    $day = $yesterday->toDateString();
    $scope = new AnalyticsQuery($day, $day, propertyId: $property->id, segmentId: $segment->id);
    $read = app(SubjectExplorerRead::class);

    DB::enableQueryLog();
    DB::flushQueryLog();
    $first = $read->page($scope, 'visitor', limit: 1);
    $sql = implode("\n", array_column(DB::getQueryLog(), 'query'));
    DB::disableQueryLog();

    expect(mb_substr_count($sql, 'signals_cohort AS MATERIALIZED'))->toBe(1)
        ->and(mb_substr_count($sql, 'cohort_member'))->toBe(0)
        ->and($first['rows'][0]['id'])->toBe($identities['a']->id)
        ->and($first['rows'][0]['event_count'])->toBe(3)
        ->and($first['rows'][0]['outcome_count'])->toBe(1)
        ->and($first['next'])->not->toBeNull();

    $second = $read->page($scope, 'visitor', after: $first['next'], limit: 1);

    expect($second['rows'][0]['id'])->toBe($identities['b']->id)
        ->and($second['next'])->toBeNull();

    $timeline = $read->timeline($scope, 'visitor', $identities['a']->id);

    expect($timeline['rows'])->toHaveCount(3);
});

it('partitions linked and unlinked actors exactly in ordered and unordered funnels', function (): void {
    $property = w4bProperty('w4b-funnel-unlinked');
    $linkedWithPurchase = SignalIdentity::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'external_id' => 'w4b-unlinked-a',
    ]);
    $linkedOptional = SignalIdentity::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'external_id' => 'w4b-unlinked-b',
    ]);

    w4bEvent($property, 'visit', 'page_view', at: CarbonImmutable::parse('2026-03-11 09:00:00'), identity: $linkedWithPurchase);
    w4bEvent($property, 'purchase', 'conversion', at: CarbonImmutable::parse('2026-03-11 09:05:00'), revenue: 5000, identity: $linkedWithPurchase);
    w4bEvent($property, 'visit', 'page_view', at: CarbonImmutable::parse('2026-03-11 09:00:00'), identity: $linkedOptional);
    w4bEvent($property, 'optional', 'engagement', at: CarbonImmutable::parse('2026-03-11 09:03:00'), identity: $linkedOptional);

    $emailVisit = w4bEvent($property, 'visit', 'page_view', at: CarbonImmutable::parse('2026-03-11 08:50:00'), revenue: 250);
    $emailVisit->update(['source' => 'email']);
    $secondEmailVisit = w4bEvent($property, 'visit', 'page_view', at: CarbonImmutable::parse('2026-03-11 08:55:00'));
    $secondEmailVisit->update(['source' => 'email']);
    $unlinkedPurchase = w4bEvent($property, 'purchase', 'conversion', at: CarbonImmutable::parse('2026-03-11 09:10:00'), revenue: 9000);
    $unlinkedPurchase->update(['source' => 'email']);

    foreach ([$linkedWithPurchase, $linkedOptional] as $identity) {
        SignalEvent::query()->where('tracked_property_id', $property->id)
            ->where('signal_identity_id', $identity->id)
            ->where('event_name', 'visit')
            ->update(['source' => 'search']);
    }

    $steps = [
        ['label' => 'Visit', 'event_name' => 'visit'],
        ['label' => 'Optional', 'event_name' => 'optional', 'optional' => true],
        ['label' => 'Purchase', 'event_name' => 'purchase'],
    ];
    $ordered = SavedSignalReport::query()->create([
        'name' => 'W4B Ordered Unlinked Funnel',
        'slug' => 'w4b-ordered-unlinked-funnel',
        'tracked_property_id' => $property->id,
        'report_type' => 'conversion_funnel',
        'settings' => ['funnel_breakdown' => 'source', 'funnel_steps' => $steps],
    ]);
    $unordered = SavedSignalReport::query()->create([
        'name' => 'W4B Unordered Unlinked Funnel',
        'slug' => 'w4b-unordered-unlinked-funnel',
        'tracked_property_id' => $property->id,
        'report_type' => 'conversion_funnel',
        'settings' => ['funnel_order' => 'unordered', 'funnel_breakdown' => 'source', 'funnel_steps' => $steps],
    ]);
    $service = app(ConversionFunnelReportService::class);

    foreach ([$ordered, $unordered] as $report) {
        $stages = $service->stages($property->id, '2026-03-11', '2026-03-11', null, $report->id);

        expect(array_column($stages, 'count'))->toBe([4, 4, 1])
            ->and(array_column($stages, 'matched_count'))->toBe([4, 1, 1])
            ->and($stages[2]['revenue_minor'])->toBe(5000)
            ->and($stages[2]['currency'])->toBe('MYR')
            ->and($stages[2]['average_duration_seconds'])->toBe(300.0)
            ->and($stages[1]['average_duration_seconds'])->toBe(180.0);

        $stageZero = collect($stages[0]['breakdown'])->keyBy('value');
        $stageOne = collect($stages[1]['breakdown'])->keyBy('value');
        $stageTwo = collect($stages[2]['breakdown'])->keyBy('value');

        expect($stageZero['email']['count'])->toBe(2)
            ->and($stageZero['email']['matched_count'])->toBe(2)
            ->and($stageZero['search']['count'])->toBe(2)
            ->and($stageZero['search']['matched_count'])->toBe(2)
            ->and($stageOne['email']['count'])->toBe(2)
            ->and($stageOne['email']['matched_count'])->toBe(0)
            ->and($stageOne['search']['count'])->toBe(2)
            ->and($stageOne['search']['matched_count'])->toBe(1)
            ->and($stageTwo['email']['count'])->toBe(0)
            ->and($stageTwo['email']['matched_count'])->toBe(0)
            ->and($stageTwo['search']['count'])->toBe(1)
            ->and($stageTwo['search']['matched_count'])->toBe(1)
            ->and($stageTwo['search']['revenue'])->toBe(['MYR' => 5000]);
    }
});
