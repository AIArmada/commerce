<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Commerce\Api;

use AIArmada\Cart\Cart;
use AIArmada\Checkout\Models\CheckoutSession;

final readonly class PreparedAdmissionCheckout
{
    public function __construct(
        public Cart | CheckoutSession $intent,
        public string $currency,
        public string $fingerprint,
    ) {}
}
