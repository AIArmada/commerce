<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Support;

use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\Checkout\Runtime\CheckoutTaxContextResolver;

final class DefaultCheckoutTaxContextResolver implements CheckoutTaxContextResolver
{
    public function resolve(CheckoutSession $session, ?string $lineId): array
    {
        return [];
    }
}
