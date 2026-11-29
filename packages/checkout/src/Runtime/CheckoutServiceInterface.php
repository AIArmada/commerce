<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Runtime;

use AIArmada\Checkout\Data\CheckoutResult;
use AIArmada\Checkout\Models\CheckoutSession;

interface CheckoutServiceInterface
{
    /**
     * Start a new checkout session from a cart.
     *
     * The package verifies that a caller-supplied customer id exists and is
     * not owned by a different owner than the ambient context. Hosts must
     * additionally ensure the cart belongs to the authenticated actor before
     * calling; cart ownership lives in the cart package.
     */
    public function startCheckout(string $cartId, ?string $customerId = null): CheckoutSession;

    /**
     * Resume an existing checkout session.
     */
    public function resumeCheckout(string $sessionId): CheckoutSession;

    /**
     * Process the checkout through all configured steps in the authorized owner context.
     */
    public function processCheckout(CheckoutSession $session): CheckoutResult;

    /**
     * Retry payment for a failed checkout session.
     */
    public function retryPayment(CheckoutSession $session): CheckoutResult;

    /**
     * Cancel an in-progress checkout session.
     */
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
