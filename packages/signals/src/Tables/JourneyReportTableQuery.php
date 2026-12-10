<?php

declare(strict_types=1);

namespace AIArmada\Signals\Tables;

use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use Closure;
use Illuminate\Database\Eloquent\Builder;

interface JourneyReportTableQuery
{
    /** @return Closure(): Builder<SignalSession> */
    public function tableQuery(?string $trackedPropertyId = null, ?string $from = null, ?string $until = null, ?string $signalSegmentId = null, ?string $savedReportId = null): Closure;
}
