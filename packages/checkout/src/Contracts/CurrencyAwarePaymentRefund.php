<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Contracts;

use AIArmada\Checkout\Data\PaymentResult;

interface CurrencyAwarePaymentRefund
{
    public function refundInCurrency(string $paymentId, int $amount, string $currency, ?string $reason = null): PaymentResult;
}
