<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Drivers\Stripe;

use AIArmada\Cashier\Contracts\BillableContract;
use AIArmada\Cashier\Contracts\CheckoutBuilderContract;
use AIArmada\Cashier\Contracts\CheckoutContract;
use AIArmada\Cashier\Drivers\StripeGateway;
use AIArmada\Cashier\Support\ActionGuard;

/**
 * Builder for Stripe checkout sessions.
 */
class StripeCheckoutBuilder implements CheckoutBuilderContract
{
    protected ?BillableContract $billable = null;

    /**
     * The prices for the checkout.
     *
     * @var array<string, int>
     */
    protected array $lineItems = [];

    protected ?string $success = null;

    protected ?string $cancel = null;

    protected string $checkoutMode = 'payment';

    protected ?string $couponCode = null;

    protected bool $allowPromos = false;

    protected bool $collectTax = false;

    /**
     * The metadata.
     *
     * @var array<string, mixed>
     */
    protected array $meta = [];

    protected ?int $trial = null;

    public function __construct(
        protected StripeGateway $gateway,
        ?BillableContract $customer = null
    ) {
        $this->billable = $customer;
    }

    public function customer(BillableContract $customer): static
    {
        $this->billable = $customer;

        return $this;
    }

    public function price(string $price, int $quantity = 1): static
    {
        $this->lineItems[$price] = $quantity;

        return $this;
    }

    /**
     * Add multiple prices/products to the checkout.
     *
     * @param  array<string, int>  $prices
     */
    public function prices(array $prices): static
    {
        foreach ($prices as $price => $quantity) {
            $this->price($price, $quantity);
        }

        return $this;
    }

    public function successUrl(string $url): static
    {
        $this->success = $url;

        return $this;
    }

    public function cancelUrl(string $url): static
    {
        $this->cancel = $url;

        return $this;
    }

    /**
     * Set the mode (payment, subscription, setup).
     */
    public function mode(string $mode): static
    {
        $this->checkoutMode = $mode;

        return $this;
    }

    /**
     * Apply a coupon or promotion code.
     */
    public function coupon(string $coupon): static
    {
        $this->couponCode = $coupon;

        return $this;
    }

    public function allowPromotionCodes(bool $allow = true): static
    {
        $this->allowPromos = $allow;

        return $this;
    }

    public function collectTaxIds(bool $collect = true): static
    {
        $this->collectTax = $collect;

        return $this;
    }

    /**
     * Set metadata for the checkout.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function metadata(array $metadata): static
    {
        $this->meta = $metadata;

        return $this;
    }

    public function trialDays(int $days): static
    {
        $this->trial = $days;

        return $this;
    }

    public function create(): CheckoutContract
    {
        if ($this->billable !== null) {
            ActionGuard::assertBillableInScope($this->billable);
        }

        $lineItems = collect($this->lineItems)->map(function ($quantity, $price) {
            return [
                'price' => $price,
                'quantity' => $quantity,
            ];
        })->values()->all();

        $options = [
            'mode' => $this->checkoutMode,
            'line_items' => $lineItems,
            'success_url' => $this->success ?? url('/'),
            'cancel_url' => $this->cancel ?? url('/'),
        ];

        if ($this->billable && $this->billable->gatewayId('stripe')) {
            $options['customer'] = $this->billable->gatewayId('stripe');
        }

        if ($this->couponCode) {
            $options['discounts'] = [['coupon' => $this->couponCode]];
        }

        if ($this->allowPromos) {
            $options['allow_promotion_codes'] = true;
        }

        if ($this->collectTax) {
            $options['tax_id_collection'] = ['enabled' => true];
        }

        if (! empty($this->meta)) {
            $options['metadata'] = $this->meta;
        }

        if ($this->trial && $this->checkoutMode === 'subscription') {
            $options['subscription_data'] = [
                'trial_period_days' => $this->trial,
            ];
        }

        $session = $this->gateway->client()->checkout->sessions->create($options);

        return new StripeCheckout($session);
    }
}
