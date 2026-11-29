<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Drivers\Payment;

use AIArmada\Checkout\Contracts\PaymentGatewayAdapterFactory;
use AIArmada\Checkout\Runtime\PaymentProcessorInterface;
use AIArmada\CommerceSupport\Contracts\Payment\PaymentGatewayInterface;

final class UniversalPaymentGatewayAdapterFactory implements PaymentGatewayAdapterFactory
{
    public function make(PaymentGatewayInterface $gateway): PaymentProcessorInterface
    {
        return new PaymentGatewayAdapter($gateway);
    }
}
