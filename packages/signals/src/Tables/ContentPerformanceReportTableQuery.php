<?php

declare(strict_types=1);

namespace AIArmada\Signals\Tables;

use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use Closure;
use Illuminate\Database\Eloquent\Builder;

/**
 * Filament table base-query seam for the content performance report.
 *
 * The factory returns a fresh read-only base query; Filament composes
 * search, sort, filter, and pagination on it server-side. Implementations
 * must not mutate domain state through the returned builder.
 */
interface ContentPerformanceReportTableQuery
{
    /** @return Closure(): Builder<SignalEvent> */
    public function tableQuery(?string $trackedPropertyId = null, ?string $from = null, ?string $until = null, ?string $signalSegmentId = null, ?string $savedReportId = null): Closure;
}
