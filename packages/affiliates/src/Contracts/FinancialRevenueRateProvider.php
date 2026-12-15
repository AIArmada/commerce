<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Contracts;

use DateTimeInterface;

interface FinancialRevenueRateProvider
{
    /**
     * Return an immutable, owner-authorized decimal major-unit rate effective at $asOf.
     * Use approved local evidence, never live I/O or an undated reporting-rate fallback.
     * Return null when evidence is unavailable in the active owner scope.
     */
    public function rate(string $from, string $to, DateTimeInterface $asOf): ?string;
}
