<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Runtime;

use AIArmada\Checkout\Models\CheckoutSession;

interface CheckoutTaxContextResolver
{
    /**
     * Resolve transaction-specific tax eligibility and sourcing from trusted
     * server-side data. A null line ID identifies the shipping charge.
     *
     * Never copy eligibility assertions from customer-controlled snapshots.
     *
     * @return array<string, mixed>
     */
    public function resolve(CheckoutSession $session, ?string $lineId): array;
}
