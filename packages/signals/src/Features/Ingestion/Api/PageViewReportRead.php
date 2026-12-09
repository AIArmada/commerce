<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Api;

use Carbon\CarbonImmutable;
use Closure;

interface PageViewReportRead
{
    public function tableQuery(?string $signalSegmentId = null, ?string $trackedPropertyId = null, ?CarbonImmutable $from = null, ?CarbonImmutable $until = null): Closure;

    public function segmentFilter(?string $segmentId): Closure;
}
