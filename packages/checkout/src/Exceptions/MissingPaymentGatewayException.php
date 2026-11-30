<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Exceptions;

final class MissingPaymentGatewayException extends CheckoutException
{
    public static function noGatewayInstalled(): self
    {
        return new self(
            'No payment gateway is registered. Install a first-party gateway (aiarmada/cashier, aiarmada/cashier-chip, aiarmada/chip) or tag a custom PaymentProcessorInterface / PaymentGatewayInterface.',
            ['available_packages' => ['aiarmada/cashier', 'aiarmada/cashier-chip', 'aiarmada/chip']],
        );
    }

    public static function gatewayNotFound(string $gateway): self
    {
        return new self(
            "Payment gateway '{$gateway}' is not available",
            ['requested_gateway' => $gateway],
        );
    }
}
