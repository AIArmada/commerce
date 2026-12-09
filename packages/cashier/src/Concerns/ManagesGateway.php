<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Concerns;

use AIArmada\Cashier\Actions\SetPreferredGateway;
use AIArmada\Cashier\Contracts\CheckoutBuilderContract;
use AIArmada\Cashier\Contracts\CustomerContract;
use AIArmada\Cashier\Contracts\GatewayContract;
use AIArmada\Cashier\Contracts\InvoiceContract;
use AIArmada\Cashier\Contracts\PaymentContract;
use AIArmada\Cashier\Contracts\PaymentMethodContract;
use AIArmada\Cashier\Contracts\SubscriptionBuilderContract;
use AIArmada\Cashier\Contracts\SubscriptionContract;
use AIArmada\Cashier\Facades\Cashier;

trait ManagesGateway
{
    public function gateway(?string $name = null): GatewayContract
    {
        return Cashier::gateway($name ?? $this->preferredGateway());
    }

    public function preferredGateway(): string
    {
        return $this->preferred_gateway ?? config('cashier.default', 'stripe');
    }

    public function setPreferredGateway(string $gateway): static
    {
        app(SetPreferredGateway::class)->handle($this, $gateway);

        return $this;
    }

    public function gatewayId(?string $gateway = null): ?string
    {
        $gateway = $gateway ?? $this->preferredGateway();

        if ($gateway === 'chip') {
            return $this->resolveChipGatewayId();
        }

        $column = $gateway . '_id';

        return $this->normalizeGatewayId($this->{$column} ?? null);
    }

    public function hasGatewayId(?string $gateway = null): bool
    {
        $gateway = $gateway ?? $this->preferredGateway();

        if ($gateway === 'chip' && method_exists($this, 'hasChipId')) {
            return (bool) $this->hasChipId();
        }

        return $this->gatewayId($gateway) !== null;
    }

    private function resolveChipGatewayId(): ?string
    {
        if (! method_exists($this, 'chipId')) {
            return null;
        }

        return $this->normalizeGatewayId($this->chipId());
    }

    private function normalizeGatewayId(mixed $gatewayId): ?string
    {
        if (! is_string($gatewayId)) {
            return null;
        }

        $gatewayId = mb_trim($gatewayId);

        return $gatewayId !== '' ? $gatewayId : null;
    }

    /**
     * Create or get a customer on the preferred gateway.
     *
     * @param  array<string, mixed>  $options
     */
    public function createOrGetCustomer(?string $gateway = null, array $options = []): CustomerContract
    {
        return $this->gateway($gateway)->createCustomer($this, $options);
    }

    /**
     * Update customer on the preferred gateway.
     *
     * @param  array<string, mixed>  $options
     */
    public function updateCustomer(?string $gateway = null, array $options = []): CustomerContract
    {
        return $this->gateway($gateway)->updateCustomer($this, $options);
    }

    /**
     * Sync customer information to the gateway.
     *
     * @param  array<string, mixed>  $options
     */
    public function syncCustomer(?string $gateway = null, array $options = []): CustomerContract
    {
        return $this->gateway($gateway)->syncCustomer($this, $options);
    }

    /**
     * Create a one-time charge.
     *
     * @param  array<string, mixed>  $options
     */
    public function chargeWithGateway(int $amount, string $paymentMethod, ?string $gateway = null, array $options = []): PaymentContract
    {
        return $this->gateway($gateway)->charge($this, $amount, $paymentMethod, $options);
    }

    /**
     * Create a new subscription builder for the given type.
     *
     * @param  string|array<string>  $prices
     */
    public function newGatewaySubscription(string $type, string | array $prices = [], ?string $gateway = null): SubscriptionBuilderContract
    {
        return $this->gateway($gateway)->newSubscription($this, $type, $prices);
    }

    public function checkoutWithGateway(?string $gateway = null): CheckoutBuilderContract
    {
        return $this->gateway($gateway)->checkout($this);
    }

    /**
     * Get all subscriptions across all gateways.
     *
     * @return list<SubscriptionContract>
     */
    public function allGatewaySubscriptions(): array
    {
        $subscriptions = [];

        foreach (Cashier::supportedGateways() as $gateway) {
            $subscriptions = [...$subscriptions, ...$this->gateway($gateway)->subscriptions($this)];
        }

        return $subscriptions;
    }

    /**
     * Get subscriptions for a specific gateway.
     *
     * @return list<SubscriptionContract>
     */
    public function gatewaySubscriptions(?string $gateway = null): array
    {
        return $this->gateway($gateway)->subscriptions($this);
    }

    public function gatewaySubscription(string $type, ?string $gateway = null): ?SubscriptionContract
    {
        foreach ($this->gatewaySubscriptions($gateway) as $subscription) {
            if ($subscription->type() === $type) {
                return $subscription;
            }
        }

        return null;
    }

    public function subscribedViaGateway(string $type = 'default', ?string $price = null, ?string $gateway = null): bool
    {
        $subscription = $this->gatewaySubscription($type, $gateway);

        if (! $subscription || ! $subscription->valid()) {
            return false;
        }

        return $price ? $subscription->hasPrice($price) : true;
    }

    /**
     * Get all payment methods across all gateways.
     *
     * @return list<PaymentMethodContract>
     */
    public function allGatewayPaymentMethods(): array
    {
        $methods = [];

        foreach (Cashier::supportedGateways() as $gateway) {
            $methods = [...$methods, ...$this->gateway($gateway)->paymentMethods($this)];
        }

        return $methods;
    }

    /**
     * Get payment methods for a specific gateway.
     *
     * @return list<PaymentMethodContract>
     */
    public function gatewayPaymentMethods(?string $gateway = null, ?string $type = null): array
    {
        return $this->gateway($gateway)->paymentMethods($this, $type);
    }

    public function defaultGatewayPaymentMethod(?string $gateway = null): ?PaymentMethodContract
    {
        return $this->gateway($gateway)->defaultPaymentMethod($this);
    }

    /**
     * Create a setup intent for adding payment methods.
     *
     * @param  array<string, mixed>  $options
     */
    public function createGatewaySetupIntent(?string $gateway = null, array $options = []): mixed
    {
        return $this->gateway($gateway)->createSetupIntent($this, $options);
    }

    /**
     * Get all invoices across all gateways.
     *
     * @param  array<string, mixed>  $parameters
     * @return list<InvoiceContract>
     */
    public function allGatewayInvoices(array $parameters = []): array
    {
        $invoices = [];

        foreach (Cashier::supportedGateways() as $gateway) {
            $invoices = [...$invoices, ...$this->gateway($gateway)->invoices($this, $parameters)];
        }

        return $invoices;
    }

    /**
     * Get invoices for a specific gateway.
     *
     * @param  array<string, mixed>  $parameters
     * @return list<InvoiceContract>
     */
    public function gatewayInvoices(?string $gateway = null, array $parameters = []): array
    {
        return $this->gateway($gateway)->invoices($this, $parameters);
    }

    /**
     * Get the customer portal URL for a gateway.
     *
     * @param  array<string, mixed>  $options
     */
    public function gatewayBillingPortalUrl(string $returnUrl, ?string $gateway = null, array $options = []): string
    {
        return $this->gateway($gateway)->customerPortalUrl($this, $returnUrl, $options);
    }
}
