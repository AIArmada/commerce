<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Api;

use Carbon\CarbonImmutable;
use Closure;

interface DailyTelemetryRead
{
    public function forProperty(CarbonImmutable $date, string $propertyId): DailyTelemetry;

    public function forHour(CarbonImmutable $hour, string $propertyId): DailyTelemetry;

    /** @return array{timezone: string, cutoff: CarbonImmutable, prunedBefore: CarbonImmutable|null} */
    public function lockProjectionProperty(string $propertyId): array;

    /** @return iterable<DailyTelemetry> */
    public function forRange(CarbonImmutable $from, CarbonImmutable $to): iterable;

    /** @param Closure(): int $callback */
    public function forOwners(Closure $callback): int;
}
