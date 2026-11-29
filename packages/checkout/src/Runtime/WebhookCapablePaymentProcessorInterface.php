<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Runtime;

use AIArmada\CommerceSupport\Contracts\Payment\WebhookHandlerInterface;

/**
 * Optional extension for payment processors that receive asynchronous
 * gateway webhooks through checkout's unified webhook pipeline.
 */
interface WebhookCapablePaymentProcessorInterface extends PaymentProcessorInterface
{
    /**
     * Get the webhook handler responsible for signature verification and payload parsing.
     */
    public function getWebhookHandler(): WebhookHandlerInterface;

    /**
     * Get the relative webhook path segment for this processor (e.g. 'chip', 'stripe', 'toyyibpay').
     */
    public function getWebhookPath(): string;
}
