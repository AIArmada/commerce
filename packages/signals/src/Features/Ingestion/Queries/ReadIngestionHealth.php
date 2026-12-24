<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Queries;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Signals\Features\Ingestion\Api\IngestionHealthRead;
use AIArmada\Signals\Features\Ingestion\Api\PrivacyPostureRead;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Reporting\Api\ProjectionHealth;
use AIArmada\Signals\Support\RetentionPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class ReadIngestionHealth implements IngestionHealthRead
{
    private const int EXACT_COUNT_RELTUPLES_THRESHOLD = 500_000;

    private const int PROCESSED_WINDOW_HOURS = 24;

    /**
     * Cap work on the prune-backlog count with a LIMIT subquery so health checks
     * never stall on millions of unpruned events, while remaining exact for any
     * backlog smaller than this ceiling.
     */
    private const int EXPIRED_EVENTS_COUNT_CAP = 100_000;

    public function __construct(
        private ProjectionHealth $projections,
        private PrivacyPostureRead $privacyPosture,
    ) {}

    /** @return array<string, mixed> */
    public function snapshot(?string $propertyId = null, bool $exact = false): array
    {
        if (OwnerScopeConfigFactory::forModelClass(SignalInbox::class)->enabled) {
            OwnerContext::assertResolvedOrExplicitGlobal(OwnerContext::resolve(), 'Signals health requires an owner context.');
        }

        if ($propertyId !== null && ! Str::isUuid($propertyId)) {
            throw new InvalidArgumentException('Invalid tracked property identifier.');
        }

        $now = CarbonImmutable::now();
        $receipts = SignalInbox::query()->forOwner();
        $events = SignalEvent::query()->forOwner();

        if ($propertyId !== null) {
            $receipts->where('tracked_property_id', $propertyId);
            $events->where('tracked_property_id', $propertyId);
        }

        $pendingRow = (clone $receipts)->where('status', 'pending')->toBase()->selectRaw(
            'COUNT(*) AS pending, '
            . 'COUNT(*) FILTER (WHERE available_at <= ?) AS ready_count, '
            . 'COUNT(*) FILTER (WHERE available_at > ?) AS backoff_count, '
            . 'MIN(created_at) AS oldest_pending_at, '
            . 'MIN(created_at) FILTER (WHERE available_at <= ?) AS oldest_ready_at, '
            . 'COALESCE(SUM(attempts), 0) AS pending_attempts',
            [$now, $now, $now],
        )->first();

        $windowStart = $now->subHours(self::PROCESSED_WINDOW_HOURS);
        $windowQuery = (clone $receipts)->whereIn('status', ['processed', 'discarded', 'quarantined']);

        if (! $exact) {
            $windowQuery->where('processed_at', '>=', $windowStart);
        }

        $statsRow = $windowQuery->toBase()->selectRaw(
            "COUNT(*) FILTER (WHERE status = 'processed') AS processed, "
            . "COUNT(*) FILTER (WHERE status = 'processed' AND processed_at >= ?) AS processed_in_window, "
            . "COUNT(*) FILTER (WHERE status = 'discarded') AS discarded, "
            . "COUNT(*) FILTER (WHERE status = 'quarantined') AS quarantined, "
            . 'COALESCE(SUM(attempts), 0) AS window_attempts, '
            . "MAX(EXTRACT(EPOCH FROM (processed_at - created_at))) FILTER (WHERE status = 'processed') AS max_processing_seconds, "
            . 'MAX(processed_at) AS last_processed_at',
            [$windowStart],
        )->first();

        $oldest = $pendingRow?->oldest_pending_at === null ? null : CarbonImmutable::parse((string) $pendingRow->oldest_pending_at);
        $oldestReady = $pendingRow?->oldest_ready_at === null ? null : CarbonImmutable::parse((string) $pendingRow->oldest_ready_at);
        $lastProcessedValue = $statsRow?->last_processed_at;
        $processedCount = (int) ($statsRow->processed ?? 0);
        $processedInWindow = (int) ($statsRow->processed_in_window ?? 0);

        $eventCounts = $this->resolveEventCounts($events, $propertyId, $exact);
        $expiredEventsCount = $this->countExpiredEvents($events, $propertyId, $now);
        $projectionSnapshot = $this->projections->snapshot($propertyId);

        return [
            'pending' => (int) ($pendingRow->pending ?? 0),
            'processed' => $processedCount,
            'processed_in_window' => $processedInWindow,
            'discarded' => (int) ($statsRow->discarded ?? 0),
            'quarantined' => (int) ($statsRow->quarantined ?? 0),
            'attempts' => (int) ($pendingRow->pending_attempts ?? 0) + (int) ($statsRow->window_attempts ?? 0),
            'oldest_pending_at' => $oldest?->toIso8601String(),
            'oldest_pending_seconds' => $oldest === null ? null : max(0, (int) $oldest->diffInSeconds($now)),
            'last_processed_at' => $lastProcessedValue === null ? null : CarbonImmutable::parse((string) $lastProcessedValue)->toIso8601String(),
            'max_processing_seconds' => $statsRow?->max_processing_seconds === null ? null : (float) $statsRow->max_processing_seconds,
            'retained_events' => $eventCounts['retained_events'],
            'retained_events_approximate' => $eventCounts['retained_events_approximate'],
            'retained_events_is_approximate' => $eventCounts['retained_events_is_approximate'],
            'expired_events_count' => $expiredEventsCount,
            'stage_lag' => [
                'inbox_ready_count' => (int) ($pendingRow->ready_count ?? 0),
                'inbox_backoff_count' => (int) ($pendingRow->backoff_count ?? 0),
                'inbox_oldest_ready_seconds' => $oldestReady === null ? null : max(0, (int) $oldestReady->diffInSeconds($now)),
                'projection_event_pending' => $projectionSnapshot['event_pending'],
                'projection_rebuild_pending' => $projectionSnapshot['rebuild_pending'],
                'projection_oldest_pending_seconds' => $projectionSnapshot['oldest_pending_seconds'],
                'hourly_freshness_seconds' => $projectionSnapshot['hourly_freshness_seconds'],
                'daily_freshness_seconds' => $projectionSnapshot['daily_freshness_seconds'],
            ],
            'projections' => $projectionSnapshot,
            'privacy' => $this->privacyPosture->current($propertyId)->toArray(),
        ];
    }

    /**
     * @param  Builder<SignalEvent>  $events
     * @return array{retained_events: int, retained_events_approximate: int, retained_events_is_approximate: bool}
     */
    private function resolveEventCounts(Builder $events, ?string $propertyId, bool $exact): array
    {
        $tableName = (new SignalEvent)->getTable();
        $reltuples = $this->estimateEventTableRows($events, $tableName);

        if ($exact || $reltuples < self::EXACT_COUNT_RELTUPLES_THRESHOLD) {
            $exactCount = $events->count();

            return [
                'retained_events' => $exactCount,
                'retained_events_approximate' => $propertyId === null && $reltuples > 0 ? $reltuples : $exactCount,
                'retained_events_is_approximate' => false,
            ];
        }

        if ($propertyId === null) {
            return [
                'retained_events' => $reltuples,
                'retained_events_approximate' => $reltuples,
                'retained_events_is_approximate' => true,
            ];
        }

        // Bounded estimate for a single property when the table exceeds the exact-count threshold.
        $boundedSubquery = (clone $events)
            ->selectRaw('1')
            ->limit(self::EXACT_COUNT_RELTUPLES_THRESHOLD + 1);
        $boundedCount = (int) $events->getConnection()->query()
            ->fromSub($boundedSubquery->toBase(), 'bounded_events')
            ->count();
        $isApproximate = $boundedCount > self::EXACT_COUNT_RELTUPLES_THRESHOLD;
        $reported = $isApproximate ? self::EXACT_COUNT_RELTUPLES_THRESHOLD : $boundedCount;

        return [
            'retained_events' => $reported,
            'retained_events_approximate' => $reported,
            'retained_events_is_approximate' => $isApproximate,
        ];
    }

    /**
     * @param  Builder<SignalEvent>  $events
     */
    private function estimateEventTableRows(Builder $events, string $tableName): int
    {
        $row = $events->getConnection()->selectOne(
            'SELECT GREATEST(COALESCE(reltuples, 0)::bigint, 0) AS estimate FROM pg_class WHERE oid = to_regclass(?)',
            [$tableName],
        );

        return (int) ($row->estimate ?? 0);
    }

    /**
     * @param  Builder<SignalEvent>  $events
     */
    private function countExpiredEvents(Builder $events, ?string $propertyId, CarbonImmutable $now): int
    {
        $owner = OwnerContext::resolve();
        $ownerType = $owner?->getMorphClass();
        $ownerId = $owner === null ? null : (string) $owner->getKey();
        $settings = null;

        if ($propertyId !== null) {
            $property = TrackedProperty::query()->forOwner()->whereKey($propertyId)->first(['owner_type', 'owner_id', 'settings']);

            if ($property !== null) {
                $ownerType = $property->owner_type;
                $ownerId = $property->owner_id;
                $settings = $property->settings;
            }
        }

        $cutoff = $now->subDays(RetentionPolicy::days('events', $ownerType, $ownerId, $settings));
        $expiredSubquery = (clone $events)
            ->where('occurred_at', '<', $cutoff)
            ->selectRaw('1')
            ->limit(self::EXPIRED_EVENTS_COUNT_CAP);

        return (int) $events->getConnection()->query()
            ->fromSub($expiredSubquery->toBase(), 'expired_events')
            ->count();
    }
}
