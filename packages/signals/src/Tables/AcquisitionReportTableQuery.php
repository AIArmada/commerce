<?php

declare(strict_types=1);

namespace AIArmada\Signals\Tables;

use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use Closure;
use Illuminate\Database\Eloquent\Builder;

/**
 * Filament table base-query seam for the acquisition report.
 *
 * The factory returns a fresh read-only base query; Filament composes
 * search, sort, filter, and pagination on it server-side. Implementations
 * must not mutate domain state through the returned builder.
 */
interface AcquisitionReportTableQuery
{
    /** @return Closure(): Builder<SignalEvent> */
    public function tableQuery(?string $trackedPropertyId = null, ?string $from = null, ?string $until = null, ?string $signalSegmentId = null, ?string $attributionModel = null, ?string $savedReportId = null): Closure;

    /** @return Closure(Builder<SignalEvent>, string): Builder<SignalEvent> */
    public function campaignSearch(?string $attributionModel = null, ?string $savedReportId = null): Closure;
}
