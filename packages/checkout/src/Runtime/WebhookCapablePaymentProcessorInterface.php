<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Runtime;

use AIArmada\CommerceSupport\Contracts\Payment\WebhookHandlerInterface;

interface WebhookCapablePaymentProcessorInterface extends PaymentProcessorInterface
{
    public function getWebhookHandler(): WebhookHandlerInterface;

    public function getWebhookPath(): string;
}
