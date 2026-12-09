<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Runtime;

use AIArmada\Checkout\Contracts\PaymentCompensationInterface;
use AIArmada\Checkout\Data\PaymentResult;

interface ProviderAwarePaymentProcessorInterface extends PaymentCompensationInterface, PaymentProcessorInterface
{
    public function resolveProvider(?string $selectedProvider = null): ?string;

    public function refundForProvider(
        string $provider,
        string $paymentId,
        int $amount,
        ?string $reason = null,
    ): PaymentResult;

    public function voidPaymentForProvider(
        string $provider,
        string $paymentId,
        ?string $reason = null,
    ): PaymentResult;

    public function checkStatusForProvider(string $provider, string $paymentId): PaymentResult;
}
