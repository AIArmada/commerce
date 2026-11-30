<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Drivers\Stripe;

use AIArmada\Cashier\Contracts\CheckoutContract;
use AIArmada\Cashier\Contracts\CustomerContract;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use Stripe\Checkout\Session;
use UnexpectedValueException;

/**
 * Wrapper for Stripe checkout session.
 */
class StripeCheckout implements CheckoutContract
{
    public function __construct(
        protected Session $session
    ) {}

    public function id(): string
    {
        return $this->session->id;
    }

    public function gateway(): string
    {
        return 'stripe';
    }

    public function url(): string
    {
        return $this->session->url ?? throw new UnexpectedValueException('Stripe checkout session has no hosted URL.');
    }

    public function successUrl(): string
    {
        return $this->session->success_url ?? throw new UnexpectedValueException('Stripe checkout session has no success URL.');
    }

    public function cancelUrl(): string
    {
        return $this->session->cancel_url ?? throw new UnexpectedValueException('Stripe checkout session has no cancel URL.');
    }

    public function status(): string
    {
        return $this->session->status ?? 'open';
    }

    public function paymentStatus(): string
    {
        return $this->session->payment_status;
    }

    public function isComplete(): bool
    {
        return $this->status() === 'complete';
    }

    public function isSuccessful(): bool
    {
        return $this->paymentStatus() === 'paid';
    }

    public function isPending(): bool
    {
        return $this->paymentStatus() === 'unpaid' && $this->status() === 'open';
    }

    public function isExpired(): bool
    {
        return $this->status() === 'expired';
    }

    /**
     * Get the total amount in cents.
     */
    public function rawTotal(): int
    {
        return $this->session->amount_total ?? 0;
    }

    public function total(): string
    {
        return MoneyFormatter::formatMinorWithCode($this->rawTotal(), $this->currency());
    }

    public function currency(): string
    {
        return mb_strtoupper($this->session->currency ?? 'USD');
    }

    public function customer(): ?CustomerContract
    {
        // Would need to resolve from Stripe
        return null;
    }

    public function asGatewayCheckout(): Session
    {
        return $this->session;
    }
}
