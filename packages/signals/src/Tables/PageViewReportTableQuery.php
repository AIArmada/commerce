<?php

declare(strict_types=1);

namespace AIArmada\Signals\Tables;

use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;

/**
 * Filament table base-query seam for the page views report.
 *
 * The factories return fresh read-only query compositions; Filament
 * composes search, sort, filter, and pagination on them server-side.
 * Implementations must not mutate domain state through the builder.
 */
interface PageViewReportTableQuery
{
    /** @return Closure(): Builder<SignalEvent> */
    public function tableQuery(?string $signalSegmentId = null, ?string $trackedPropertyId = null, ?CarbonImmutable $from = null, ?CarbonImmutable $until = null): Closure;

    /** @return Closure(Builder<SignalEvent>): Builder<SignalEvent> */
    public function segmentFilter(?string $segmentId): Closure;
}
