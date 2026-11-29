<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Runtime;

use AIArmada\CommerceSupport\Contracts\Payment\PaymentGatewayInterface;

interface PaymentGatewayAdapterFactory
{
    public function make(PaymentGatewayInterface $gateway): PaymentProcessorInterface;
}
