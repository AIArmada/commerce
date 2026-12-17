<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Api;

interface OrderLineBasisCalculation
{
    /**
     * @param  list<array<string, mixed>>  $lines
     * @param  array<string, mixed>  $options
     * @return array{lines: list<array<string, mixed>>, total_basis_minor: int, eligible_basis_minor: int}
     */
    public function calculate(array $lines, int $orderDiscountMinor, int $orderShippingMinor, array $options = []): array;
}
