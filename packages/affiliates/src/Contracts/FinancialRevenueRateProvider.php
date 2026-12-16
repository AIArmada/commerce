<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Contracts;

use AIArmada\CommerceSupport\Data\RecordReference;
use DateTimeInterface;

interface FinancialRevenueRateProvider
{
    /**
     * Return an immutable, owner-authorized decimal major-unit rate effective at $asOf.
     * Use approved local evidence, never live I/O or an undated reporting-rate fallback.
     * The supplied owner is the effective financial scope; null denotes global or unscoped operation.
     * Return null when evidence is unavailable for that exact scope.
     */
    public function rate(string $from, string $to, DateTimeInterface $asOf, ?RecordReference $owner): ?string;
}
