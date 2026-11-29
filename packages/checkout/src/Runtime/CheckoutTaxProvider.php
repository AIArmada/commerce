<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Runtime;

use AIArmada\Checkout\Models\CheckoutSession;

interface CheckoutTaxProvider
{
    /** @return array{total: int, included_total: int, additional_total: int, lines: array<string, array{discount: int, additional_tax: int, included_tax: int}>, shipping_additional_tax: int, rate: float, breakdown: array<array<string, mixed>>, taxable_amount: int, exempt: bool} */
    public function calculateTax(CheckoutSession $session): array;
}
