<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Reporting\Api;

interface ReportingApi
{
    /** @return array<string, mixed> */
    public function dashboardKpis(): array;

    /** @return list<array<string, mixed>> */
    public function kpiTrends(int $months = 6): array;
}
