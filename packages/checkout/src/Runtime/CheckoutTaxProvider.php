<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Runtime;

use AIArmada\Checkout\Models\CheckoutSession;

interface CheckoutTaxProvider
{
    /** @return array{total: int, rate: float, breakdown: array<array<string, mixed>>, taxable_amount: int, exempt: bool} */
    public function calculateTax(CheckoutSession $session): array;
}
