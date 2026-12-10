<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Queries;

use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use Illuminate\Database\Query\Builder;

final class ReportActor
{
    public const string EVENT_KIND = "CASE WHEN signal_identity_id IS NOT NULL THEN 'identity' WHEN signal_session_id IS NOT NULL THEN 'session' ELSE 'event' END";

    public const string EVENT_ID = 'COALESCE(signal_identity_id, signal_session_id, id)';

    public const string EVENT_KEY = 'tracked_property_id, ' . self::EVENT_KIND . ', ' . self::EVENT_ID;

    public const string SESSION_KEY = "tracked_property_id, CASE WHEN signal_identity_id IS NOT NULL THEN 'identity' ELSE 'session' END, COALESCE(signal_identity_id, id)";

    public const string CONVERTED_VISITORS = 'COUNT(DISTINCT (' . self::EVENT_KEY . ")) FILTER (WHERE event_category = 'conversion')";

    public static function groupedEvents(Builder $query): Builder
    {
        return $query->select('tracked_property_id')
            ->selectRaw(self::EVENT_KIND . ' AS actor_kind')
            ->selectRaw(self::EVENT_ID . ' AS actor_id')
            ->selectRaw("BOOL_OR(event_category = 'conversion') AS converted")
            ->groupByRaw(self::EVENT_KEY);
    }

    public static function countGroupedActors(Builder $query): Builder
    {
        return $query->getConnection()->query()->fromSub($query, 'actors')
            ->selectRaw("COUNT(*) FILTER (WHERE actor_kind = 'identity') AS identities")
            ->selectRaw('COUNT(*) AS visitors')
            ->selectRaw('COUNT(*) FILTER (WHERE converted) AS converted_visitors');
    }

    public static function conversionRate(int $convertedVisitors, int $visitors): float
    {
        return $visitors === 0 ? 0.0 : round($convertedVisitors / $visitors * 100, 2);
    }

    /** @return array{string, string, string} */
    public static function eventKey(SignalEvent $event): array
    {
        return [
            (string) $event->tracked_property_id,
            $event->signal_identity_id !== null ? 'identity' : ($event->signal_session_id !== null ? 'session' : 'event'),
            (string) ($event->signal_identity_id ?? $event->signal_session_id ?? $event->id),
        ];
    }
}
