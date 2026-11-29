<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Contracts;

use AIArmada\Checkout\Runtime\PaymentProcessorInterface;
use AIArmada\CommerceSupport\Contracts\Payment\PaymentGatewayInterface;

interface PaymentGatewayAdapterFactory
{
    public function make(PaymentGatewayInterface $gateway): PaymentProcessorInterface;
}
