<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\SignalsEngineTestCase;
use AIArmada\Signals\Features\Ingestion\Actions\AcceptSignalInbox;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Actions\ProcessSignalInbox;
use AIArmada\Signals\Features\Ingestion\Actions\PruneSignalTelemetry;
use AIArmada\Signals\Features\Ingestion\Models\SignalConsent;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Reporting\Actions\AggregateDailyMetrics;
use AIArmada\Signals\Features\Reporting\Actions\ProcessSignalProjections;
use AIArmada\Signals\Features\Reporting\Api\DashboardRead;
use AIArmada\Signals\Features\Reporting\Models\SignalDailyMetric;
use AIArmada\Signals\Features\Reporting\Models\SignalHourlyMetric;
use AIArmada\Signals\Features\Reporting\Models\SignalProjectionWork;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Support\EngineRace;

uses(SignalsEngineTestCase::class);

it('measures concurrent durable acceptance and reporting at daily arrival-rate profiles', function (int $dailyRate): void {
    $this->useEngine();
    $property = $this->engineProperty('Load profile ' . $dailyRate);
    $propertyId = $property->id;
    $token = app(ManageSignalConsent::class)->grant($propertyId, 'load-profile-subject', ['analytics'], CarbonImmutable::now()->addDay());
    $seconds = max(5, min(300, (int) (getenv('SIGNALS_ENGINE_LOAD_SECONDS') ?: 5)));
    $resident = max(0, min(100000000, (int) (getenv('SIGNALS_ENGINE_RESIDENT_EVENTS') ?: 0)));
    $hotPercent = max(0, min(100, (int) (getenv('SIGNALS_ENGINE_HOT_RESIDENT_PERCENT') ?: 0)));
    $hotResident = (int) floor($resident * $hotPercent / 100);
    $batchSize = max(1, min(100, (int) (getenv('SIGNALS_ENGINE_BATCH_SIZE') ?: 1)));
    $pruneEvents = max(0, min(10000, (int) (getenv('SIGNALS_ENGINE_PRUNE_EVENTS') ?: 0)));
    $expiredHour = CarbonImmutable::now()->utc()->subDays(3)->startOfHour();
    $fixtureStarted = hrtime(true);

    if ($pruneEvents > 0) {
        config()->set('signals.retention.days.events', 2);
        config()->set('signals.retention.days.inbox_processed', 2);
    }

    if ($resident > 0 || $pruneEvents > 0) {
        $hour = CarbonImmutable::now()->utc()->subDay()->startOfHour();
        $table = DB::connection()->getQueryGrammar()->wrapTable((new SignalEvent)->getTable());
        $consentId = SignalConsent::query()->forOwner()->where('tracked_property_id', $propertyId)->where('status', 'granted')->where('subject_hash', app(ManageSignalConsent::class)->subjectHash($propertyId, 'load-profile-subject'))->sole()->id;

        $offset = 0;
        $metrics = app(AggregateDailyMetrics::class);

        foreach ([[$expiredHour, $pruneEvents], [$hour, $resident - $hotResident], [$hour->addDay(), $hotResident]] as [$fixtureHour, $size]) {
            if ($size === 0) {
                continue;
            }

            $end = $offset + $size;

            for (; $offset < $end; $offset += 100000) {
                DB::insert(
                    "INSERT INTO {$table} (id, tracked_property_id, owner_type, owner_id, consent_id, consent_basis, occurred_at, event_name, event_category, ingestion_source, idempotency_key, path, currency, created_at, updated_at)
                    SELECT uuidv7(), ?, ?, ?, ?, 'consent', CAST(? AS timestamptz), 'page_view', 'page_view', 'browser', 'resident-' || n, '/load-profile', ?, CAST(? AS timestamptz), CAST(? AS timestamptz)
                    FROM generate_series(CAST(? AS bigint), CAST(? AS bigint)) AS n",
                    [$propertyId, $property->owner_type, $property->owner_id, $consentId, $fixtureHour->toIso8601String(), $property->currency, $fixtureHour->toIso8601String(), $fixtureHour->toIso8601String(), $offset + 1, min($end, $offset + 100000)],
                );
            }

            $offset = $end;
            DB::statement("ANALYZE {$table}");
            $metrics->aggregateForDate($fixtureHour, $propertyId);
            $metrics->aggregateForHour($fixtureHour, $propertyId);
        }
    }

    $fixtureElapsed = (hrtime(true) - $fixtureStarted) / 1_000_000_000;
    $producers = 4;
    $rate = $dailyRate / 86400;
    $offeredRate = $rate * (getenv('SIGNALS_ENGINE_REQUIRE_RATE') === '1' ? 1.05 : 1.0);
    $perProducer = (int) ceil($offeredRate * $seconds / $producers);
    $burstPerProducer = (int) ceil($rate / $producers);
    $total = ($perProducer + $burstPerProducer) * $producers;
    $done = static fn (string $dir): bool => count(glob($dir . '/producer-*.done') ?: []) === $producers;
    $pending = static fn (): bool => SignalInbox::query()->forOwner()->where('tracked_property_id', $propertyId)->where('status', 'pending')->exists();
    $workers = [];
    $profileSql = static function (): Closure {
        $groups = [];

        if (getenv('SIGNALS_ENGINE_PROFILE_SQL') === '1') {
            DB::listen(static function (QueryExecuted $event) use (&$groups): void {
                $verb = mb_strtolower((string) strtok(mb_ltrim($event->sql), ' '));
                preg_match('/\\b(?:from|into|update)\\s+"?([a-zA-Z0-9_]+)"?/i', $event->sql, $match);
                $key = $verb . ':' . ($match[1] ?? 'other');
                $groups[$key] ??= ['count' => 0, 'milliseconds' => 0.0];
                $groups[$key]['count']++;
                $groups[$key]['milliseconds'] += (float) $event->time;
            });
        }

        return static function () use (&$groups): array {
            uasort($groups, static fn (array $a, array $b): int => $b['milliseconds'] <=> $a['milliseconds']);

            return ['count' => array_sum(array_column($groups, 'count')), 'milliseconds' => round(array_sum(array_column($groups, 'milliseconds')), 3), 'top_groups' => array_slice($groups, 0, 12, true)];
        };
    };

    for ($producer = 0; $producer < $producers; $producer++) {
        $workers['producer-' . $producer] = static function (string $dir) use ($propertyId, $token, $producer, $producers, $offeredRate, $perProducer, $burstPerProducer, $batchSize, $profileSql): array {
            $property = TrackedProperty::query()->forOwner()->findOrFail($propertyId);
            $accept = app(AcceptSignalInbox::class);
            $sql = $profileSql();
            $start = hrtime(true);
            $steadyElapsed = 0.0;
            $latencies = [];
            $arrivalLatencies = [];
            $burstLatencies = [];

            for ($i = 0; $i < $perProducer + $burstPerProducer;) {
                $size = min($batchSize, $i < $perProducer ? $perProducer - $i : $perProducer + $burstPerProducer - $i);
                $scheduled = $start + (int) (min($i + $size - 1, $perProducer) * $producers / $offeredRate * 1_000_000_000);
                $remaining = $scheduled - hrtime(true);

                if ($remaining > 0) {
                    usleep((int) ($remaining / 1000));
                }

                $payloads = [];

                for ($j = $i; $j < $i + $size; $j++) {
                    $payloads[] = [
                        'event_name' => 'page_view',
                        'event_category' => 'page_view',
                        'consent_token' => $token,
                        'idempotency_key' => 'profile-' . $producer . '-' . $j,
                        'anonymous_id' => 'visitor-' . $producer . '-' . intdiv($j, 20),
                        'session_identifier' => 'session-' . $producer . '-' . intdiv($j, 20),
                        'path' => '/load-profile',
                    ];
                }

                $before = hrtime(true);
                $receipts = $batchSize === 1
                    ? [$accept->accept($property, $payloads[0], false)]
                    : $accept->acceptBatch($property, $payloads, false);
                $after = hrtime(true);

                foreach ($receipts as $index => $receipt) {
                    if ($receipt['status'] !== 'pending' || ($receipt['duplicate'] ?? true) || ($receipt['receipt_id'] ?? null) === null) {
                        throw new RuntimeException('The load profile did not durably accept a unique event.');
                    }

                    $arrivalAt = $start + (int) (min($i + $index, $perProducer) * $producers / $offeredRate * 1_000_000_000);
                    $latencies[] = ($after - $before) / 1_000_000;
                    $arrivalLatencies[] = ($after - $arrivalAt) / 1_000_000;

                    if ($i >= $perProducer) {
                        $burstLatencies[] = ($after - $arrivalAt) / 1_000_000;
                    }
                }

                if (count($receipts) !== $size) {
                    throw new RuntimeException('The load profile returned incomplete batch receipts.');
                }

                $i += $size;

                if ($i === $perProducer) {
                    $steadyElapsed = ($after - $start) / 1_000_000_000;
                }
            }

            file_put_contents($dir . '/producer-' . $producer . '.done', '1');

            return ['service_ms' => $latencies, 'arrival_ms' => $arrivalLatencies, 'burst_ms' => $burstLatencies, 'elapsed_seconds' => (hrtime(true) - $start) / 1_000_000_000, 'steady_elapsed_seconds' => $steadyElapsed, 'sql' => $sql()];
        };
    }

    for ($worker = 0; $worker < 2; $worker++) {
        $workers['consumer-' . $worker] = static function (string $dir) use ($done, $pending, $seconds, $profileSql): array {
            $sql = $profileSql();
            $processed = 0;
            $skipped = 0;
            $retried = 0;
            $deadline = microtime(true) + $seconds + 120;

            do {
                $result = app(ProcessSignalInbox::class)->run(64);
                $processed += $result['processed'];
                $skipped += $result['skipped'];
                $retried += $result['retried'];

                if ($result['processed'] === 0) {
                    usleep(10000);
                }

                if (microtime(true) > $deadline) {
                    throw new RuntimeException('Inbox failed to drain within the load profile deadline: ' . json_encode(['processed' => $processed, 'skipped' => $skipped, 'retried' => $retried, 'sql' => $sql()], JSON_THROW_ON_ERROR));
                }
            } while (! $done($dir) || $pending());

            return ['processed' => $processed, 'skipped' => $skipped, 'retried' => $retried, 'finished_at' => hrtime(true), 'sql' => $sql()];
        };
    }

    $workers['projection'] = static function (string $dir) use ($done, $pending, $propertyId, $seconds, $profileSql): array {
        $sql = $profileSql();
        $processed = 0;
        $deadline = microtime(true) + $seconds + 120;

        do {
            $result = app(ProcessSignalProjections::class)->run(500);
            $processed += $result['processed'];

            if (microtime(true) > $deadline) {
                throw new RuntimeException('Projection work failed to drain within the load profile deadline: ' . json_encode(['processed' => $processed, 'sql' => $sql()], JSON_THROW_ON_ERROR));
            }

            usleep(100000);
        } while (! $done($dir) || $pending() || SignalProjectionWork::query()->forOwner()->where('tracked_property_id', $propertyId)->exists());

        file_put_contents($dir . '/projection.done', '1');

        return ['processed' => $processed, 'finished_at' => hrtime(true), 'sql' => $sql()];
    };

    $workers['dashboard'] = static function (string $dir) use ($propertyId, $seconds, $profileSql): array {
        $sql = $profileSql();
        $dashboard = app(DashboardRead::class);
        $uncached = [];
        $warm = [];
        $deadline = microtime(true) + $seconds + 120;

        do {
            $start = hrtime(true);
            DB::transaction(static fn (): array => $dashboard->summary($propertyId));
            $uncached[] = (hrtime(true) - $start) / 1_000_000;
            $dashboard->summary($propertyId);
            $start = hrtime(true);
            $dashboard->summary($propertyId);
            $warm[] = (hrtime(true) - $start) / 1_000_000;

            if (microtime(true) > $deadline) {
                throw new RuntimeException('Dashboard profile exceeded its deadline.');
            }

            usleep(200000);
        } while (is_file($dir . '/projection.done') === false);

        return ['uncached_ms' => $uncached, 'warm_ms' => $warm, 'sql' => $sql()];
    };

    if ($pruneEvents > 0) {
        $workers['pruner'] = static function (string $dir) use ($propertyId, $expiredHour, $seconds, $profileSql): array {
            $sql = $profileSql();
            $removed = 0;
            $passes = 0;
            $latencies = [];
            $deadline = microtime(true) + $seconds + 120;

            do {
                $start = hrtime(true);
                $removed += app(PruneSignalTelemetry::class)->run(500)['total'];
                $latencies[] = (hrtime(true) - $start) / 1_000_000;
                $passes++;

                $remaining = SignalEvent::query()->forOwner()->where('tracked_property_id', $propertyId)
                    ->where('occurred_at', '<', $expiredHour->addHour())->exists();

                if (microtime(true) > $deadline) {
                    throw new RuntimeException('Retention pruning failed to drain within the load profile deadline.');
                }

                if (! is_file($dir . '/projection.done') || $remaining) {
                    usleep(1000000);
                }
            } while (! is_file($dir . '/projection.done') || $remaining);

            return ['removed' => $removed, 'passes' => $passes, 'latencies_ms' => $latencies, 'sql' => $sql()];
        };
    }

    $profileStarted = hrtime(true);
    $results = EngineRace::run($workers, $seconds + 150);
    $profileElapsed = (hrtime(true) - $profileStarted) / 1_000_000_000;
    $p95 = static function (array $samples): float {
        sort($samples, SORT_NUMERIC);

        return round((float) $samples[max(0, (int) ceil(count($samples) * 0.95) - 1)], 3);
    };
    $acceptance = [];
    $arrival = [];
    $burst = [];
    $elapsed = 0.0;
    $steadyElapsed = 0.0;

    for ($producer = 0; $producer < $producers; $producer++) {
        $result = $results['producer-' . $producer];
        $acceptance = [...$acceptance, ...$result['service_ms']];
        $arrival = [...$arrival, ...$result['arrival_ms']];
        $burst = [...$burst, ...$result['burst_ms']];
        $elapsed = max($elapsed, $result['elapsed_seconds']);
        $steadyElapsed = max($steadyElapsed, $result['steady_elapsed_seconds']);
    }

    $counts = [
        'receipts' => SignalInbox::query()->forOwner()->where('tracked_property_id', $propertyId)->count(),
        'processed' => SignalInbox::query()->forOwner()->where('tracked_property_id', $propertyId)->where('status', 'processed')->count(),
        'events' => $property->events()->count(),
        'daily' => (int) SignalDailyMetric::query()->forOwner()->where('tracked_property_id', $propertyId)->sum('events'),
        'hourly' => (int) SignalHourlyMetric::query()->forOwner()->where('tracked_property_id', $propertyId)->sum('events'),
    ];
    $sizes = [];

    foreach ([new SignalEvent, new SignalInbox, new SignalProjectionWork, new SignalDailyMetric, new SignalHourlyMetric] as $model) {
        $sizes[$model->getTable()] = (int) (DB::selectOne('SELECT pg_total_relation_size(CAST(? AS regclass)) AS bytes', [$model->getTable()])->bytes ?? 0);
    }

    $steadyRate = ($perProducer * $producers) / $steadyElapsed;
    $processedRate = $total / $profileElapsed;
    $profile = [
        'daily_rate_model' => $dailyRate,
        'scheduled_events_per_second' => round($rate, 3),
        'offered_events_per_second' => round($offeredRate, 3),
        'offered_rate_headroom_percent' => round(($offeredRate / $rate - 1) * 100, 3),
        'steady_seconds' => $seconds,
        'batch_size' => $batchSize,
        'steady_acceptance_events_per_second' => round($steadyRate, 3),
        'effective_processed_events_per_second' => round($processedRate, 3),
        'arrival_and_drain_rate_met' => $steadyRate >= $rate && $processedRate >= $rate,
        'producers' => $producers,
        'consumers' => 2,
        'projection_workers' => 1,
        'dashboard_readers' => 1,
        'pruning_workers' => $pruneEvents > 0 ? 1 : 0,
        'expired_fixture_events' => $pruneEvents,
        'pruned_records' => $results['pruner']['removed'] ?? 0,
        'pruning_passes' => $results['pruner']['passes'] ?? 0,
        'pruning_p95_ms' => $pruneEvents > 0 ? $p95($results['pruner']['latencies_ms']) : null,
        'burst_events' => $burstPerProducer * $producers,
        'accepted_events' => $total,
        'resident_fixture_events' => $resident,
        'hot_resident_fixture_events' => $hotResident,
        'resident_fixture_elapsed_seconds' => round($fixtureElapsed, 3),
        'producer_elapsed_seconds' => round($elapsed, 3),
        'profile_elapsed_seconds' => round($profileElapsed, 3),
        'inbox_finished_seconds' => round((max($results['consumer-0']['finished_at'], $results['consumer-1']['finished_at']) - $profileStarted) / 1_000_000_000, 3),
        'projection_finished_seconds' => round(($results['projection']['finished_at'] - $profileStarted) / 1_000_000_000, 3),
        'post_producer_drain_seconds' => round(max(0, $profileElapsed - $elapsed), 3),
        'inbox_skipped_claims' => $results['consumer-0']['skipped'] + $results['consumer-1']['skipped'],
        'inbox_retries' => $results['consumer-0']['retried'] + $results['consumer-1']['retried'],
        'sql_profiles' => array_map(static fn (array $worker): array => $worker['sql'], $results),
        'acceptance_samples' => count($acceptance),
        'dashboard_samples' => count($results['dashboard']['uncached_ms']),
        'acceptance_p95_ms' => $p95($acceptance),
        'scheduled_to_commit_p95_ms' => $p95($arrival),
        'burst_scheduled_to_commit_p95_ms' => $p95($burst),
        'dashboard_uncached_p95_ms' => $p95($results['dashboard']['uncached_ms']),
        'dashboard_warm_p95_ms' => $p95($results['dashboard']['warm_ms']),
        'counts' => $counts,
        'physical_relation_bytes_shared_test_database' => $sizes,
        'postgres' => $this->engineVersionAndIsolation(),
        'php' => PHP_VERSION,
        'runner' => getenv('RUNNER_NAME') ?: php_uname(),
        'cpu_info' => is_readable('/proc/cpuinfo') ? mb_substr((string) file_get_contents('/proc/cpuinfo'), 0, 512) : null,
        'memory_info' => is_readable('/proc/meminfo') ? mb_substr((string) file_get_contents('/proc/meminfo'), 0, 128) : null,
        'shared_buffers' => DB::selectOne('SHOW shared_buffers')->shared_buffers,
        'cache' => 'process-local array; dashboard uncached transaction and warmed cache; OS/database cache not flushed',
    ];
    fwrite(STDOUT, 'SIGNALS_LOAD_PROFILE ' . json_encode($profile, JSON_THROW_ON_ERROR) . PHP_EOL);

    expect($counts)->toBe(['receipts' => $total, 'processed' => $total, 'events' => $total + $resident, 'daily' => $total + $resident + $pruneEvents, 'hourly' => $total + $resident + $pruneEvents])
        ->and($results['consumer-0']['processed'] + $results['consumer-1']['processed'])->toBe($total)
        ->and($results['projection']['processed'])->toBe($total)
        ->and($pending())->toBeFalse()
        ->and(SignalProjectionWork::query()->forOwner()->where('tracked_property_id', $propertyId)->exists())->toBeFalse()
        ->and(count($acceptance))->toBe($total)
        ->and(count($results['dashboard']['uncached_ms']))->toBeGreaterThan(0)
        ->and($profile['acceptance_p95_ms'])->toBeLessThanOrEqual(100.0)
        ->and($profile['dashboard_uncached_p95_ms'])->toBeLessThanOrEqual(500.0);

    if ($pruneEvents > 0) {
        expect($results['pruner']['removed'])->toBe($pruneEvents)
            ->and($results['pruner']['passes'])->toBeGreaterThan(0)
            ->and($property->fresh()->raw_pruned_before)->not->toBeNull()
            ->and(SignalEvent::query()->forOwner()->where('tracked_property_id', $propertyId)
                ->where('occurred_at', '<', $expiredHour->addHour())->exists())->toBeFalse();
    }

    if (getenv('SIGNALS_ENGINE_REQUIRE_RATE') === '1') {
        expect($profile['arrival_and_drain_rate_met'])->toBeTrue();
    }
})->with(match (getenv('SIGNALS_ENGINE_DAILY_RATE') ?: '') {
    '' => [1000000, 10000000],
    '1000000' => [1000000],
    '10000000' => [10000000],
    default => throw new InvalidArgumentException('Unsupported Signals daily rate profile.'),
});
