<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Reporting\Queries;

use AIArmada\Inventory\Features\Reporting\Api\ReportingApi;

final readonly class EloquentReportingApi implements ReportingApi
{
    public function __construct(
        private InventoryKpiService $kpis,
    ) {}

    public function dashboardKpis(): array
    {
        return $this->kpis->getDashboardKpis();
    }

    public function kpiTrends(int $months = 6): array
    {
        return array_values($this->kpis->getKpiTrends($months)->values()->all());
    }
}
