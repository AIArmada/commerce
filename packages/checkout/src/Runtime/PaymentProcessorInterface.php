<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Runtime;

use AIArmada\Checkout\Data\PaymentRequest;
use AIArmada\Checkout\Data\PaymentResult;
use AIArmada\Checkout\Models\CheckoutSession;

interface PaymentProcessorInterface
{
    public function getIdentifier(): string;

    public function getName(): string;

    public function isAvailable(CheckoutSession $session): bool;

    public function createPayment(CheckoutSession $session, PaymentRequest $request): PaymentResult;

    /**
     * Handle payment callback/webhook.
     *
     * @param  array<string, mixed>  $payload
     */
    public function handleCallback(array $payload): PaymentResult;

    public function getRedirectUrl(CheckoutSession $session): ?string;

    public function refund(string $paymentId, int $amount, ?string $reason = null): PaymentResult;

    public function checkStatus(string $paymentId): PaymentResult;
}
