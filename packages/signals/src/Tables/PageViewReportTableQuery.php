<?php

declare(strict_types=1);

namespace AIArmada\Signals\Tables;

use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;

interface PageViewReportTableQuery
{
    /** @return Closure(): Builder<SignalEvent> */
    public function tableQuery(?string $signalSegmentId = null, ?string $trackedPropertyId = null, ?CarbonImmutable $from = null, ?CarbonImmutable $until = null): Closure;

    /** @return Closure(Builder<SignalEvent>): Builder<SignalEvent> */
    public function segmentFilter(?string $segmentId): Closure;
}
