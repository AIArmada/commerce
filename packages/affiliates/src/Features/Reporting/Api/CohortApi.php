<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Reporting\Api;

use Carbon\CarbonImmutable;

interface CohortApi
{
    /** @return array<string, array<string, mixed>> */
    public function analyzeMonthly(?CarbonImmutable $from = null, ?CarbonImmutable $to = null, int $monthsToTrack = 12): array;

    /** @return array<int, array{month: int, avg_retention: float, avg_revenue: float, avg_conversions: float, sample_size: int}> */
    public function calculateRetentionCurve(?CarbonImmutable $from = null, ?CarbonImmutable $to = null, int $maxMonths = 12): array;

    /** @return array<string, array{cohort: string, ltv: float, months_tracked: int, avg_monthly_revenue: float, projected_annual_ltv: float}> */
    public function calculateLtv(?CarbonImmutable $from = null, ?CarbonImmutable $to = null): array;

    /** @return array{best_cohort: string|null, worst_cohort: string|null, avg_ltv: float, avg_retention: float, trend: string} */
    public function compareCohorts(?CarbonImmutable $from = null, ?CarbonImmutable $to = null): array;

    /** @return array<string, array{source: string, total_affiliates: int, total_revenue: int, avg_ltv: float, conversion_rate: float}> */
    public function analyzeBySource(?CarbonImmutable $from = null, ?CarbonImmutable $to = null): array;
}
