<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Runtime;

use AIArmada\Checkout\Models\CheckoutSession;

interface ResolvesProviderCustomerInterface
{
    public function resolveProviderCustomerId(
        object $billable,
        CheckoutSession $session,
        ?string $provider = null,
    ): ?string;
}
