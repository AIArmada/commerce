<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Queries;

final class ReportActor
{
    public const string EVENT_KIND = "CASE WHEN signal_identity_id IS NOT NULL THEN 'identity' WHEN signal_session_id IS NOT NULL THEN 'session' ELSE 'event' END";

    public const string EVENT_ID = 'COALESCE(signal_identity_id, signal_session_id, id)';

    public const string EVENT_KEY = 'tracked_property_id, ' . self::EVENT_KIND . ', ' . self::EVENT_ID;

    public const string SESSION_KEY = "tracked_property_id, CASE WHEN signal_identity_id IS NOT NULL THEN 'identity' ELSE 'session' END, COALESCE(signal_identity_id, id)";
}
