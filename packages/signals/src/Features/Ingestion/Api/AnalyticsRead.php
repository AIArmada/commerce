<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Api;

interface AnalyticsRead
{
    /** @return array{rows: list<array{dimensions: array<string, string|null>, value: string|null}>, truncated: bool, currency: string|null, raw_incomplete: bool} */
    public function query(AnalyticsQuery $specification): array;

    /** @return array{rows: list<array{dimensions: array<string, string|null>, value: string|null}>, truncated: bool, currency: string|null, raw_incomplete: bool} */
    public function queryForExport(AnalyticsQuery $specification): array;
}
