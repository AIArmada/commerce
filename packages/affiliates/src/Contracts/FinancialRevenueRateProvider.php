<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Contracts;

use DateTimeInterface;

interface FinancialRevenueRateProvider
{
    public function rate(string $from, string $to, DateTimeInterface $asOf): ?string;
}
