<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Actions;

use AIArmada\Affiliates\Features\Conversions\Api\OrderLineBasisCalculation;
use AIArmada\Affiliates\Features\Conversions\Support\OrderLineBasisCalculator;

final readonly class CalculateOrderLineBasis implements OrderLineBasisCalculation
{
    public function __construct(private OrderLineBasisCalculator $calculator) {}

    /**
     * @param  list<array<string, mixed>>  $lines
     * @param  array<string, mixed>  $options
     * @return array{lines: list<array<string, mixed>>, total_basis_minor: int, eligible_basis_minor: int}
     */
    public function calculate(array $lines, int $orderDiscountMinor, int $orderShippingMinor, array $options = []): array
    {
        return $this->calculator->calculate($lines, $orderDiscountMinor, $orderShippingMinor, $options);
    }
}
