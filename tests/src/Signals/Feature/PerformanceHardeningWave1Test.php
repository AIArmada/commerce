<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Tests\OwnerResolvers\FixedOwnerResolver;
use AIArmada\Signals\Features\Ingestion\Actions\MarkSubjectProjectionWork;
use AIArmada\Signals\Features\Ingestion\Models\SignalConsent;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Reporting\Actions\AdministerDashboardLayout;
use AIArmada\Signals\Features\Reporting\Actions\AggregateDailyMetrics;
use AIArmada\Signals\Features\Reporting\Actions\AppendProjectionWork;
use AIArmada\Signals\Features\Reporting\Actions\PruneDailyMetrics;
use AIArmada\Signals\Features\Reporting\Api\RecordProjectionWork;
use AIArmada\Signals\Features\Reporting\Models\SavedSignalReport;
use AIArmada\Signals\Features\Reporting\Models\SignalDailyActor;
use AIArmada\Signals\Features\Reporting\Models\SignalHourlyActor;
use AIArmada\Signals\Features\Reporting\Models\SignalProjectionWork;
use AIArmada\Signals\Features\Reporting\Models\SignalReportExport;
use AIArmada\Signals\Features\Reporting\Models\SignalReportSchedule;
use AIArmada\Signals\Features\Reporting\Queries\ReadReportExport;
use AIArmada\Signals\Features\Reporting\Queries\ReadReportSchedules;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(SignalsTestCase::class);

/**
 * @param  array<string, mixed>  $attributes
 */
function createWave1ProjectionWork(string $propertyId, array $attributes): SignalProjectionWork
{
    return SignalProjectionWork::query()->create(array_merge([
        'tracked_property_id' => $propertyId,
        'occurred_at' => CarbonImmutable::parse('2026-12-01T10:15:00Z'),
        'session_started_at' => null,
        'session_delta' => 0,
        'bounced_delta' => 0,
        'daily_pending' => true,
        'hourly_pending' => true,
        'session_daily_pending' => false,
        'session_hourly_pending' => false,
    ], $attributes));
}

function wave1WorkVersion(string $id): string
{
    $row = DB::selectOne('SELECT xmin::text AS version FROM signal_projection_work WHERE id = ?', [$id]);

    return (string) $row->version;
}

it('appends 5000 projection work rows without exceeding PostgreSQL bind limits', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Wave1 Append', 'slug' => 'wave1-append', 'timezone' => 'UTC', 'currency' => 'MYR']);
    $base = CarbonImmutable::parse('2026-12-01T10:15:00Z');
    $items = [];

    foreach (range(1, 5000) as $index) {
        $items[] = [
            'eventId' => (string) Str::uuid7(),
            'propertyId' => $property->id,
            'ownerType' => $property->owner_type,
            'ownerId' => $property->owner_id === null ? null : (string) $property->owner_id,
            'occurredAt' => $base->addMinutes($index),
            'sessionStartedAt' => null,
            'sessionDelta' => 0,
            'bouncedDelta' => 0,
        ];
    }

    app(AppendProjectionWork::class)->appendBatch($items);

    expect(SignalProjectionWork::query()->where('tracked_property_id', $property->id)->count())->toBe(5000);
});

it('flushes subject projection work in bounded batches while streaming buckets', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Wave1 Subject', 'slug' => 'wave1-subject', 'timezone' => 'UTC', 'currency' => 'MYR']);
    $consent = SignalConsent::query()->create([
        'tracked_property_id' => $property->id,
        'subject_hash' => hash('sha256', 'wave1-subject'),
        'status' => 'granted',
        'purposes' => ['analytics'],
        'decided_at' => CarbonImmutable::now(),
    ]);

    $now = CarbonImmutable::now()->toIso8601String();
    $rows = [];

    foreach (range(0, 1004) as $index) {
        $rows[] = [
            'id' => (string) Str::uuid7(),
            'tracked_property_id' => $property->id,
            'consent_id' => $consent->id,
            'owner_type' => $property->owner_type,
            'owner_id' => $property->owner_id,
            'occurred_at' => CarbonImmutable::parse('2026-01-01T00:15:00Z')->addHours($index)->toIso8601String(),
            'event_name' => 'custom.wave1',
            'event_category' => 'custom',
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    SignalEvent::query()->insert($rows);

    $recorder = new class implements RecordProjectionWork
    {
        /** @var list<int> */
        public array $batches = [];

        public function append(
            string $eventId,
            string $propertyId,
            ?string $ownerType,
            ?string $ownerId,
            CarbonImmutable $occurredAt,
            ?CarbonImmutable $sessionStartedAt,
            int $sessionDelta = 0,
            int $bouncedDelta = 0,
            string $workKind = 'event',
        ): void {}

        public function appendBatch(array $items): void
        {
            $this->batches[] = count($items);
        }
    };

    app()->instance(RecordProjectionWork::class, $recorder);
    app(MarkSubjectProjectionWork::class)->handle($property, $consent->id);

    expect($recorder->batches)->toBe([1000, 5]);
});

it('leaves unrelated daily projection work untouched and deletes only fully completed rows on rebuild', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Wave1 Daily', 'slug' => 'wave1-daily', 'timezone' => 'UTC', 'currency' => 'MYR']);

    $completed = createWave1ProjectionWork($property->id, [
        'occurred_at' => CarbonImmutable::parse('2026-12-01T10:15:00Z'),
        'daily_pending' => true,
        'hourly_pending' => false,
    ]);
    $unrelated = createWave1ProjectionWork($property->id, [
        'occurred_at' => CarbonImmutable::parse('2026-12-05T10:15:00Z'),
        'daily_pending' => true,
        'hourly_pending' => true,
    ]);
    $partial = createWave1ProjectionWork($property->id, [
        'occurred_at' => CarbonImmutable::parse('2026-12-01T11:15:00Z'),
        'daily_pending' => true,
        'hourly_pending' => true,
    ]);
    $sessionPartial = createWave1ProjectionWork($property->id, [
        'occurred_at' => CarbonImmutable::parse('2026-12-05T12:15:00Z'),
        'session_started_at' => CarbonImmutable::parse('2026-12-01T09:00:00Z'),
        'session_delta' => 1,
        'daily_pending' => false,
        'hourly_pending' => false,
        'session_daily_pending' => true,
        'session_hourly_pending' => true,
    ]);

    $unrelatedVersion = wave1WorkVersion($unrelated->id);
    $unrelatedUpdatedAt = $unrelated->updated_at->toIso8601String();

    app(AggregateDailyMetrics::class)->aggregateForDate(CarbonImmutable::parse('2026-12-01'), $property->id);

    $unrelatedAfter = SignalProjectionWork::query()->whereKey($unrelated->id)->firstOrFail();
    $partialAfter = SignalProjectionWork::query()->whereKey($partial->id)->firstOrFail();
    $sessionAfter = SignalProjectionWork::query()->whereKey($sessionPartial->id)->firstOrFail();

    expect(SignalProjectionWork::query()->whereKey($completed->id)->exists())->toBeFalse()
        ->and($unrelatedAfter->daily_pending)->toBeTrue()
        ->and($unrelatedAfter->hourly_pending)->toBeTrue()
        ->and(wave1WorkVersion($unrelated->id))->toBe($unrelatedVersion)
        ->and($unrelatedAfter->updated_at->toIso8601String())->toBe($unrelatedUpdatedAt)
        ->and($partialAfter->daily_pending)->toBeFalse()
        ->and($partialAfter->hourly_pending)->toBeTrue()
        ->and($sessionAfter->session_daily_pending)->toBeFalse()
        ->and($sessionAfter->session_hourly_pending)->toBeTrue();
});

it('leaves unrelated hourly projection work untouched on hourly rebuild', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Wave1 Hourly', 'slug' => 'wave1-hourly', 'timezone' => 'UTC', 'currency' => 'MYR']);

    $partial = createWave1ProjectionWork($property->id, [
        'occurred_at' => CarbonImmutable::parse('2026-12-01T10:15:00Z'),
        'daily_pending' => true,
        'hourly_pending' => true,
    ]);
    $unrelated = createWave1ProjectionWork($property->id, [
        'occurred_at' => CarbonImmutable::parse('2026-12-01T11:15:00Z'),
        'daily_pending' => false,
        'hourly_pending' => true,
    ]);
    $dailyOnly = createWave1ProjectionWork($property->id, [
        'occurred_at' => CarbonImmutable::parse('2026-12-01T10:45:00Z'),
        'daily_pending' => true,
        'hourly_pending' => false,
    ]);

    $unrelatedVersion = wave1WorkVersion($unrelated->id);
    $dailyOnlyVersion = wave1WorkVersion($dailyOnly->id);

    app(AggregateDailyMetrics::class)->aggregateForHour(CarbonImmutable::parse('2026-12-01T10:00:00Z'), $property->id);

    $partialAfter = SignalProjectionWork::query()->whereKey($partial->id)->firstOrFail();
    $unrelatedAfter = SignalProjectionWork::query()->whereKey($unrelated->id)->firstOrFail();
    $dailyOnlyAfter = SignalProjectionWork::query()->whereKey($dailyOnly->id)->firstOrFail();

    expect($partialAfter->hourly_pending)->toBeFalse()
        ->and($partialAfter->daily_pending)->toBeTrue()
        ->and($unrelatedAfter->hourly_pending)->toBeTrue()
        ->and(wave1WorkVersion($unrelated->id))->toBe($unrelatedVersion)
        ->and($dailyOnlyAfter->daily_pending)->toBeTrue()
        ->and($dailyOnlyAfter->hourly_pending)->toBeFalse()
        ->and(wave1WorkVersion($dailyOnly->id))->toBe($dailyOnlyVersion);
});

it('honors a large skipped work set during projection rebuild cleanup', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Wave1 Skip', 'slug' => 'wave1-skip', 'timezone' => 'UTC', 'currency' => 'MYR']);
    $skipped = createWave1ProjectionWork($property->id, [
        'occurred_at' => CarbonImmutable::parse('2026-12-01T10:15:00Z'),
        'daily_pending' => true,
        'hourly_pending' => false,
    ]);

    $skipIds = [$skipped->id];

    foreach (range(1, 4999) as $index) {
        $skipIds[] = (string) Str::uuid7();
    }

    app(AggregateDailyMetrics::class)->aggregateWindows($property->id, [CarbonImmutable::parse('2026-12-01')], [], $skipIds);

    $after = SignalProjectionWork::query()->whereKey($skipped->id)->firstOrFail();

    expect($after->daily_pending)->toBeTrue();
});

it('drains actor-only expired rollups and skips delete queries when nothing is expired', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Wave1 Prune', 'slug' => 'wave1-prune', 'timezone' => 'UTC', 'currency' => 'MYR']);

    foreach (range(1, 3) as $index) {
        SignalDailyActor::query()->create([
            'tracked_property_id' => $property->id,
            'date' => '2020-01-01',
            'actor_kind' => 'identity',
            'actor_id' => (string) Str::uuid7(),
            'converted' => false,
        ]);
    }

    foreach (range(1, 2) as $index) {
        SignalHourlyActor::query()->create([
            'tracked_property_id' => $property->id,
            'hour_start' => CarbonImmutable::parse('2020-01-01T00:00:00Z'),
            'actor_kind' => 'identity',
            'actor_id' => (string) Str::uuid7(),
            'converted' => false,
        ]);
    }

    $prune = app(PruneDailyMetrics::class);
    $cutoff = CarbonImmutable::parse('2026-01-01T00:00:00Z');

    expect($prune->prune($property->id, $cutoff, 500))->toBe(5)
        ->and(SignalDailyActor::query()->count())->toBe(0)
        ->and(SignalHourlyActor::query()->count())->toBe(0);

    DB::enableQueryLog();
    $second = $prune->prune($property->id, $cutoff, 500);
    $deleteQueries = array_values(array_filter(
        DB::getQueryLog(),
        static fn (array $entry): bool => str_contains(mb_strtolower((string) $entry['query']), 'delete from'),
    ));
    DB::disableQueryLog();

    expect($second)->toBe(0)
        ->and($deleteQueries)->toBe([]);
});

it('deletes a tracked property with consent rows through the bounded lock query', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Wave1 Cleanup', 'slug' => 'wave1-cleanup', 'timezone' => 'UTC', 'currency' => 'MYR']);

    foreach (range(1, 120) as $index) {
        SignalConsent::query()->create([
            'tracked_property_id' => $property->id,
            'subject_hash' => hash('sha256', 'wave1-cleanup-' . $index),
            'status' => 'granted',
            'purposes' => ['analytics'],
            'decided_at' => CarbonImmutable::now(),
        ]);
    }

    DB::enableQueryLog();
    $property->delete();
    $queries = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();

    expect(TrackedProperty::query()->whereKey($property->id)->exists())->toBeFalse()
        ->and(DB::table((new SignalConsent)->getTable())->where('tracked_property_id', $property->id)->count())->toBe(0)
        ->and(implode(' ', $queries))->toContain('locked_consents');
});

it('preserves owner isolation for recent exports and schedules without loading property options', function (): void {
    $user = User::query()->firstOrFail();
    $property = TrackedProperty::query()->create(['name' => 'Wave1 Recent', 'slug' => 'wave1-recent', 'timezone' => 'UTC', 'currency' => 'MYR']);
    $now = CarbonImmutable::now();

    $export = SignalReportExport::query()->create([
        'requester_type' => $user->getMorphClass(),
        'requester_id' => (string) $user->getKey(),
        'tracked_property_id' => $property->id,
        'query_specification' => ['metric' => 'count'],
        'format' => 'json',
        'status' => 'ready',
        'available_at' => $now->subMinute(),
        'expires_at' => $now->addDay(),
    ]);

    $other = User::query()->create(['name' => 'Wave1 Other', 'email' => 'wave1-other@example.test', 'password' => 'secret']);
    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($other));
    $otherProperty = TrackedProperty::query()->create(['name' => 'Wave1 Other Property', 'slug' => 'wave1-other-property', 'timezone' => 'UTC', 'currency' => 'MYR']);
    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($user));

    SignalReportExport::query()->create([
        'requester_type' => $user->getMorphClass(),
        'requester_id' => (string) $user->getKey(),
        'tracked_property_id' => $otherProperty->id,
        'query_specification' => ['metric' => 'count'],
        'format' => 'json',
        'status' => 'ready',
        'available_at' => $now->subMinute(),
        'expires_at' => $now->addDay(),
    ]);

    $recentExports = app(ReadReportExport::class)->recent($user);

    expect(array_column($recentExports, 'id'))->toBe([$export->id]);

    $report = SavedSignalReport::query()->create([
        'tracked_property_id' => $property->id,
        'name' => 'Wave1 Report',
        'slug' => 'wave1-report',
        'report_type' => 'event_explorer',
        'is_active' => true,
    ]);

    $schedule = SignalReportSchedule::query()->create([
        'requester_type' => $user->getMorphClass(),
        'requester_id' => (string) $user->getKey(),
        'saved_report_id' => $report->id,
        'tracked_property_id' => $property->id,
        'cadence' => 'daily',
        'format' => 'json',
        'next_at' => $now->addDay(),
        'available_at' => $now,
    ]);

    SignalReportSchedule::query()->create([
        'requester_type' => $user->getMorphClass(),
        'requester_id' => (string) $user->getKey(),
        'saved_report_id' => $report->id,
        'tracked_property_id' => $otherProperty->id,
        'cadence' => 'daily',
        'format' => 'json',
        'next_at' => $now->addDay(),
        'available_at' => $now,
    ]);

    $recentSchedules = app(ReadReportSchedules::class)->recent($user);

    expect(array_column($recentSchedules, 'id'))->toBe([$schedule->id]);
});

it('batches dashboard report lookups and preserves missing report failures', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Wave1 Dashboard', 'slug' => 'wave1-dashboard', 'timezone' => 'UTC', 'currency' => 'MYR']);

    $first = SavedSignalReport::query()->create([
        'tracked_property_id' => $property->id,
        'name' => 'Wave1 First',
        'slug' => 'wave1-first',
        'report_type' => 'event_explorer',
        'is_active' => true,
    ]);
    $second = SavedSignalReport::query()->create([
        'tracked_property_id' => $property->id,
        'name' => 'Wave1 Second',
        'slug' => 'wave1-second',
        'report_type' => 'event_explorer',
        'is_active' => true,
    ]);

    DB::enableQueryLog();
    $dashboardId = app(AdministerDashboardLayout::class)->save(null, 'Wave1 Dash', [
        ['report_id' => $first->id, 'width' => 1, 'compare' => false],
        ['report_id' => $second->id, 'width' => 2, 'compare' => true],
        ['report_id' => $first->id, 'width' => 1, 'compare' => false],
    ]);
    $reportQueries = array_values(array_filter(
        DB::getQueryLog(),
        static fn (array $entry): bool => str_contains(mb_strtolower((string) $entry['query']), 'saved_reports')
            && str_contains(mb_strtolower((string) $entry['query']), 'select'),
    ));
    DB::disableQueryLog();

    expect($dashboardId)->toBeString()
        ->and($reportQueries)->toHaveCount(1)
        ->and(fn () => app(AdministerDashboardLayout::class)->save(null, 'Wave1 Missing', [
            ['report_id' => (string) Str::uuid7(), 'width' => 1, 'compare' => false],
        ]))->toThrow(ModelNotFoundException::class);
});
