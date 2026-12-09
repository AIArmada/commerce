<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Api;

use Closure;

interface LiveActivityReportRead
{
    /**
     * @return array{events:int,page_views:int,conversions:int,revenue_minor?:int,currency?:string,revenue?:array<string, int>}
     */
    public function summary(?string $trackedPropertyId = null, ?string $from = null, ?string $until = null, ?string $signalSegmentId = null): array;

    public function tableQuery(?string $trackedPropertyId = null, ?string $from = null, ?string $until = null, ?string $signalSegmentId = null): Closure;
}
