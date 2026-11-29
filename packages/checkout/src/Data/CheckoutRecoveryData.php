<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Data;

final readonly class CheckoutRecoveryData
{
    public function __construct(
        public ?string $purchaserEmail,
        public ?string $paymentRedirectUrl,
    ) {}
}
