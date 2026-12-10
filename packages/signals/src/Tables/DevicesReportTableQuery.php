<?php

declare(strict_types=1);

namespace AIArmada\Signals\Tables;

use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use Closure;
use Illuminate\Database\Eloquent\Builder;

interface DevicesReportTableQuery
{
    /** @return Closure(): Builder<SignalSession> */
    public function dimensionQuery(string $dimension, ?string $trackedPropertyId = null, ?string $from = null, ?string $until = null, ?string $signalSegmentId = null, bool $excludeBots = true): Closure;
}
