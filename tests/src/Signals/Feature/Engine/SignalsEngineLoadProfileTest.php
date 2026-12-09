<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\SignalsEngineTestCase;
use AIArmada\Signals\Features\Ingestion\Actions\AcceptSignalInbox;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Actions\ProcessSignalInbox;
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
    $fixtureStarted = hrtime(true);

    if ($resident > 0) {
        $hour = CarbonImmutable::now()->utc()->subDay()->startOfHour();
        $table = DB::connection()->getQueryGrammar()->wrapTable((new SignalEvent)->getTable());
        $consentId = SignalConsent::query()->forOwner()->where('tracked_property_id', $propertyId)->where('status', 'granted')->where('subject_hash', app(ManageSignalConsent::class)->subjectHash($propertyId, 'load-profile-subject'))->sole()->id;

        for ($offset = 0; $offset < $resident; $offset += 100000) {
            DB::insert(
                "INSERT INTO {$table} (id, tracked_property_id, owner_type, owner_id, consent_id, occurred_at, event_name, event_category, ingestion_source, idempotency_key, path, currency, created_at, updated_at)
                SELECT uuidv7(), ?, ?, ?, ?, CAST(? AS timestamptz), 'page_view', 'page_view', 'browser', 'resident-' || n, '/load-profile', ?, CAST(? AS timestamptz), CAST(? AS timestamptz)
                FROM generate_series(CAST(? AS bigint), CAST(? AS bigint)) AS n",
                [$propertyId, $property->owner_type, $property->owner_id, $consentId, $hour->toIso8601String(), $property->currency, $hour->toIso8601String(), $hour->toIso8601String(), $offset + 1, min($resident, $offset + 100000)],
            );
        }

        $metrics = app(AggregateDailyMetrics::class);
        $metrics->aggregateForDate($hour, $propertyId);
        $metrics->aggregateForHour($hour, $propertyId);
    }

    $fixtureElapsed = (hrtime(true) - $fixtureStarted) / 1_000_000_000;
    $producers = 4;
    $rate = $dailyRate / 86400;
    $perProducer = (int) ceil($rate * $seconds / $producers);
    $burstPerProducer = (int) ceil($rate / $producers);
    $total = ($perProducer + $burstPerProducer) * $producers;
    $done = static fn (string $dir): bool => count(glob($dir . '/producer-*.done') ?: []) === $producers;
    $pending = static fn (): bool => SignalInbox::query()->forOwner()->where('tracked_property_id', $propertyId)->where('status', 'pending')->exists();
    $workers = [];

    for ($producer = 0; $producer < $producers; $producer++) {
        $workers['producer-' . $producer] = static function (string $dir) use ($propertyId, $token, $producer, $producers, $rate, $perProducer, $burstPerProducer): array {
            $property = TrackedProperty::query()->forOwner()->findOrFail($propertyId);
            $accept = app(AcceptSignalInbox::class);
            $start = hrtime(true);
            $latencies = [];
            $arrivalLatencies = [];
            $burstLatencies = [];

            for ($i = 0; $i < $perProducer + $burstPerProducer; $i++) {
                $scheduled = $start + (int) (min($i, $perProducer) * $producers / $rate * 1_000_000_000);
                $remaining = $scheduled - hrtime(true);

                if ($remaining > 0) {
                    usleep((int) ($remaining / 1000));
                }

                $before = hrtime(true);
                $receipt = $accept->accept($property, [
                    'event_name' => 'page_view',
                    'event_category' => 'page_view',
                    'consent_token' => $token,
                    'idempotency_key' => 'profile-' . $producer . '-' . $i,
                    'anonymous_id' => 'visitor-' . $producer . '-' . intdiv($i, 20),
                    'session_identifier' => 'session-' . $producer . '-' . intdiv($i, 20),
                    'path' => '/load-profile',
                ], false);

                if ($receipt['status'] !== 'pending' || $receipt['duplicate'] || $receipt['receipt_id'] === null) {
                    throw new RuntimeException('The load profile did not durably accept a unique event.');
                }

                $after = hrtime(true);
                $latencies[] = ($after - $before) / 1_000_000;
                $arrivalLatencies[] = ($after - $scheduled) / 1_000_000;

                if ($i >= $perProducer) {
                    $burstLatencies[] = ($after - $scheduled) / 1_000_000;
                }
            }

            file_put_contents($dir . '/producer-' . $producer . '.done', '1');

            return ['service_ms' => $latencies, 'arrival_ms' => $arrivalLatencies, 'burst_ms' => $burstLatencies, 'elapsed_seconds' => (hrtime(true) - $start) / 1_000_000_000];
        };
    }

    for ($worker = 0; $worker < 2; $worker++) {
        $workers['consumer-' . $worker] = static function (string $dir) use ($done, $pending, $seconds): int {
            $processed = 0;
            $deadline = microtime(true) + $seconds + 120;

            do {
                $result = app(ProcessSignalInbox::class)->run(64);
                $processed += $result['processed'];

                if ($result['processed'] === 0) {
                    usleep(10000);
                }

                if (microtime(true) > $deadline) {
                    throw new RuntimeException('Inbox failed to drain within the load profile deadline.');
                }
            } while (! $done($dir) || $pending());

            return $processed;
        };
    }

    $workers['projection'] = static function (string $dir) use ($done, $pending, $propertyId, $seconds): int {
        $processed = 0;
        $deadline = microtime(true) + $seconds + 120;

        do {
            $result = app(ProcessSignalProjections::class)->run(500);
            $processed += $result['processed'];

            if (microtime(true) > $deadline) {
                throw new RuntimeException('Projection work failed to drain within the load profile deadline.');
            }

            usleep(100000);
        } while (! $done($dir) || $pending() || SignalProjectionWork::query()->forOwner()->where('tracked_property_id', $propertyId)->exists());

        file_put_contents($dir . '/projection.done', '1');

        return $processed;
    };

    $workers['dashboard'] = static function (string $dir) use ($propertyId, $seconds): array {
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

        return ['uncached_ms' => $uncached, 'warm_ms' => $warm];
    };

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

    for ($producer = 0; $producer < $producers; $producer++) {
        $result = $results['producer-' . $producer];
        $acceptance = [...$acceptance, ...$result['service_ms']];
        $arrival = [...$arrival, ...$result['arrival_ms']];
        $burst = [...$burst, ...$result['burst_ms']];
        $elapsed = max($elapsed, $result['elapsed_seconds']);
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

    $profile = [
        'daily_rate_model' => $dailyRate,
        'scheduled_events_per_second' => round($rate, 3),
        'steady_seconds' => $seconds,
        'producers' => $producers,
        'consumers' => 2,
        'projection_workers' => 1,
        'dashboard_readers' => 1,
        'burst_events' => $burstPerProducer * $producers,
        'accepted_events' => $total,
        'resident_fixture_events' => $resident,
        'resident_fixture_elapsed_seconds' => round($fixtureElapsed, 3),
        'producer_elapsed_seconds' => round($elapsed, 3),
        'profile_elapsed_seconds' => round($profileElapsed, 3),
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

    expect($counts)->toBe(['receipts' => $total, 'processed' => $total, 'events' => $total + $resident, 'daily' => $total + $resident, 'hourly' => $total + $resident])
        ->and($results['consumer-0'] + $results['consumer-1'])->toBe($total)
        ->and($results['projection'])->toBe($total)
        ->and($pending())->toBeFalse()
        ->and(SignalProjectionWork::query()->forOwner()->where('tracked_property_id', $propertyId)->exists())->toBeFalse()
        ->and(count($acceptance))->toBe($total)
        ->and(count($results['dashboard']['uncached_ms']))->toBeGreaterThan(0)
        ->and($profile['acceptance_p95_ms'])->toBeLessThanOrEqual(100.0)
        ->and($profile['dashboard_uncached_p95_ms'])->toBeLessThanOrEqual(500.0);
})->with([1000000, 10000000]);
