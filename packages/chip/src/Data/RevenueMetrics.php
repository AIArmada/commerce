<?php

declare(strict_types=1);

namespace AIArmada\Chip\Data;

use AIArmada\CommerceSupport\Support\MoneyFormatter;

final readonly class RevenueMetrics
{
    public function __construct(
        public int $grossRevenue,
        public int $refunds,
        public int $netRevenue,
        public int $transactionCount,
        public float $averageTransaction,
        public float $growthRate,
        public string $currency = 'MYR',
    ) {}

    public function grossRevenueFormatted(): string
    {
        return MoneyFormatter::formatMinorWithCode($this->grossRevenue, $this->currency);
    }

    public function netRevenueFormatted(): string
    {
        return MoneyFormatter::formatMinorWithCode($this->netRevenue, $this->currency);
    }

    public function averageTransactionFormatted(): string
    {
        return MoneyFormatter::formatMinorWithCode((int) round($this->averageTransaction), $this->currency);
    }

    public function hasPositiveGrowth(): bool
    {
        return $this->growthRate > 0;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'grossRevenue' => $this->grossRevenue,
            'refunds' => $this->refunds,
            'netRevenue' => $this->netRevenue,
            'transactionCount' => $this->transactionCount,
            'averageTransaction' => $this->averageTransaction,
            'growthRate' => $this->growthRate,
            'currency' => $this->currency,
        ];
    }
}
