<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Runtime;

use AIArmada\Checkout\Data\CheckoutResult;
use AIArmada\Checkout\Models\CheckoutSession;

interface CheckoutServiceInterface
{
    public function startCheckout(string $cartId, ?string $customerId = null): CheckoutSession;

    public function resumeCheckout(string $sessionId): CheckoutSession;

    public function processCheckout(CheckoutSession $session): CheckoutResult;

    public function retryPayment(CheckoutSession $session): CheckoutResult;

    public function cancelCheckout(CheckoutSession $session): CheckoutSession;

    /**
     * Handle payment callback/webhook after gateway redirect/notification.
     *
     * Route callbacks through HandleCheckoutPaymentCallback: it locks the
     * session row and wraps handling in a transaction. Direct callers must
     * provide their own authenticated owner context and trusted payment evidence.
     *
     * @param  array<string, mixed>  $payload  Optional webhook payload
     */
    public function handlePaymentCallback(
        CheckoutSession $session,
        string $callbackType,
        array $payload = [],
    ): CheckoutResult;
}
