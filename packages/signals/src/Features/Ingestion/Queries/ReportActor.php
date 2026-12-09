<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Queries;

use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;

final class ReportActor
{
    public const string EVENT_KIND = "CASE WHEN signal_identity_id IS NOT NULL THEN 'identity' WHEN signal_session_id IS NOT NULL THEN 'session' ELSE 'event' END";

    public const string EVENT_ID = 'COALESCE(signal_identity_id, signal_session_id, id)';

    public const string EVENT_KEY = 'tracked_property_id, ' . self::EVENT_KIND . ', ' . self::EVENT_ID;

    public const string SESSION_KEY = "tracked_property_id, CASE WHEN signal_identity_id IS NOT NULL THEN 'identity' ELSE 'session' END, COALESCE(signal_identity_id, id)";

    public const string CONVERTED_VISITORS = "COUNT(DISTINCT (" . self::EVENT_KEY . ")) FILTER (WHERE event_category = 'conversion')";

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
