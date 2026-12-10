<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Api;

use Carbon\CarbonImmutable;

interface DailyTelemetryRead
{
    public function forProperty(CarbonImmutable $date, string $propertyId): DailyTelemetry;

    /** @return iterable<DailyTelemetry> */
    public function forRange(CarbonImmutable $from, CarbonImmutable $to): iterable;
}
