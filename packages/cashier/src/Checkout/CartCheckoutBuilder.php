<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Checkout;

use AIArmada\Cart\Cart;
use AIArmada\Cashier\Contracts\BillableContract;
use AIArmada\Cashier\Contracts\CheckoutBuilderContract;
use AIArmada\Cashier\Contracts\CheckoutContract;
use AIArmada\Cashier\Contracts\DynamicCheckoutBuilderContract;
use AIArmada\Cashier\Contracts\GatewayContract;
use AIArmada\Cashier\Exceptions\CheckoutException;
use AIArmada\Cashier\Exceptions\InsufficientStockException;
use AIArmada\Cashier\Support\ActionGuard;
use AIArmada\Cashier\Support\CartPaymentMetadata;
use AIArmada\CommerceSupport\Contracts\Payment\LineItemInterface;
use AIArmada\Inventory\Features\Reservations\Api\CartStockAllocation;
use AIArmada\Inventory\Features\Reservations\Api\CartStockReservations;
use AIArmada\Inventory\Features\Reservations\Api\CartStockValidation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * Checkout builder that orchestrates cart → payment flow.
 *
 * Provides a fluent API for creating checkout sessions from carts:
 * - Converts cart items to payment line items
 * - Handles inventory allocation before payment
 * - Preserves cart metadata for post-payment processing
 * - Supports multiple payment gateways
 */
final class CartCheckoutBuilder
{
    private Cart $cart;

    private GatewayContract $gateway;

    private ?BillableContract $customer = null;

    private ?string $successUrl = null;

    private ?string $cancelUrl = null;

    private string $mode = 'payment';

    private bool $allocateInventory = true;

    private int $inventoryTtl = 30;

    private bool $validateStock = true;

    /** @var array<string, mixed> */
    private array $metadata = [];

    public function __construct(Cart $cart, GatewayContract $gateway)
    {
        $this->cart = $cart;
        $this->gateway = $gateway;
        $this->allocateInventory = (bool) config('checkout.integrations.inventory.enabled', true);
        $ttlSeconds = (int) config('checkout.integrations.inventory.reservation_ttl', 900);
        $this->inventoryTtl = max(1, (int) ceil($ttlSeconds / 60));
        $this->validateStock = (bool) config('checkout.integrations.inventory.validate_stock', true);
    }

    /**
     * Set the customer for the checkout.
     */
    public function customer(BillableContract $customer): self
    {
        $this->customer = $customer;

        return $this;
    }

    /**
     * Set the success redirect URL.
     */
    public function successUrl(string $url): self
    {
        $this->successUrl = $url;

        return $this;
    }

    /**
     * Set the cancel redirect URL.
     */
    public function cancelUrl(string $url): self
    {
        $this->cancelUrl = $url;

        return $this;
    }

    /**
     * Set the checkout mode.
     */
    public function mode(string $mode): self
    {
        $this->mode = $mode;

        return $this;
    }

    /**
     * Configure inventory allocation before payment.
     */
    public function allocateInventory(bool $allocate = true, int $ttlMinutes = 30): self
    {
        $this->allocateInventory = $allocate;
        $this->inventoryTtl = $ttlMinutes;

        return $this;
    }

    /**
     * Disable inventory allocation.
     */
    public function withoutInventoryAllocation(): self
    {
        $this->allocateInventory = false;

        return $this;
    }

    /**
     * Configure stock validation.
     */
    public function validateStock(bool $validate = true): self
    {
        $this->validateStock = $validate;

        return $this;
    }

    /**
     * Add metadata to the checkout.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function metadata(array $metadata): self
    {
        $this->metadata = array_merge($this->metadata, $metadata);

        return $this;
    }

    /**
     * Process the checkout: validate, allocate inventory, create payment.
     *
     * Stock validation and inventory allocation run inside a transaction.
     * The gateway call runs outside it so database locks are never held
     * across network I/O; a gateway failure releases the allocation.
     *
     * @throws CheckoutException
     */
    public function process(): CheckoutContract
    {
        if ($this->customer === null) {
            throw new InvalidArgumentException('Customer is required for checkout. Call customer() first.');
        }

        ActionGuard::assertBillableInScope($this->customer);
        $this->assertPersistedCartForInventoryAllocation();

        DB::transaction(function (): void {
            if ($this->validateStock) {
                $this->performStockValidation();
            }

            if ($this->allocateInventory) {
                $this->performInventoryAllocation();
            }
        });

        try {
            return $this->createCheckoutSession();
        } catch (Throwable $e) {
            try {
                $this->releaseInventoryAllocation();
            } catch (Throwable $cleanupException) {
                Log::error('Cashier checkout cleanup failed after a gateway error.', [
                    'gateway' => $this->gateway->name(),
                    'exception' => $cleanupException::class,
                    'message' => $cleanupException->getMessage(),
                ]);
            }

            throw $e;
        }
    }

    private function performStockValidation(): void
    {
        if (! app()->bound(CartStockValidation::class)) {
            return;
        }

        $validation = app(CartStockValidation::class)->validate($this->cart);

        if (! $validation['available']) {
            throw new InsufficientStockException('Insufficient stock for some items', $validation['issues']);
        }
    }

    private function performInventoryAllocation(): void
    {
        if (app()->bound(CartStockAllocation::class)) {
            app(CartStockAllocation::class)->reserve($this->cart, $this->inventoryTtl);
        }
    }

    private function releaseInventoryAllocation(): void
    {
        if (! $this->allocateInventory || ! app()->bound(CartStockReservations::class)) {
            return;
        }

        $id = $this->cart->getId();

        if ($id === null || mb_trim($id) === '') {
            return;
        }

        app(CartStockReservations::class)->releaseAllForCart(mb_trim($id));
    }

    private function assertPersistedCartForInventoryAllocation(): void
    {
        if (! $this->allocateInventory || ! app()->bound(CartStockAllocation::class)) {
            return;
        }

        $cartId = $this->cart->getId();

        if ($cartId === null || mb_trim($cartId) === '') {
            throw new CheckoutException('Inventory allocation requires a persisted cart. Save the cart before checkout.');
        }
    }

    /**
     * Create the checkout session with the gateway.
     */
    private function createCheckoutSession(): CheckoutContract
    {
        if (! $this->customer) {
            throw new InvalidArgumentException('Customer is required for checkout. Call customer() first.');
        }

        $checkoutBuilder = $this->gateway->checkout($this->customer);

        if ($checkoutBuilder instanceof DynamicCheckoutBuilderContract) {
            $this->addDynamicItemsToCheckout($checkoutBuilder);
        } else {
            foreach ($this->cart->getItems() as $item) {
                $this->addItemToCheckout($checkoutBuilder, $item);
            }
        }

        if ($this->successUrl) {
            $checkoutBuilder->successUrl($this->successUrl);
        }

        if ($this->cancelUrl) {
            $checkoutBuilder->cancelUrl($this->cancelUrl);
        }

        $checkoutBuilder->mode($this->mode);

        $metadata = array_merge($this->metadata, [
            CartPaymentMetadata::cartIdKey() => $this->cart->getId(),
            'cart_total' => (int) $this->cart->getCheckoutTotal()->getAmount(),
            'cart_items_count' => $this->cart->count(),
        ]);

        $checkoutBuilder->metadata($metadata);

        return $checkoutBuilder->create();
    }

    private function addDynamicItemsToCheckout(DynamicCheckoutBuilderContract $builder): void
    {
        $lineTotal = 0;

        foreach ($this->cart->getItems() as $item) {
            $metadata = $item->getLineItemMetadata();
            $priceId = $metadata['price_id'] ?? null;
            $quantity = (int) $item->getLineItemQuantity();

            if (is_string($priceId) && $priceId !== '') {
                $builder->price($priceId, $quantity);
                $lineTotal += (int) $item->getLineItemSubtotal()->getAmount();

                continue;
            }

            $unitAmount = (int) $item->getLineItemPrice()->getAmount();
            $builder->product($item->getLineItemName(), $unitAmount, $quantity);
            $lineTotal += $unitAmount * $quantity;
        }

        $delta = (int) $this->cart->getCheckoutTotal()->getAmount() - $lineTotal;

        if ($delta < 0) {
            $builder->discount(-$delta);

            return;
        }

        if ($delta === 0) {
            return;
        }

        $remaining = $delta;
        $pricing = $this->cart->getPricingResult();
        $shipping = max(0, $pricing->shippingTotal());

        if ($shipping > 0) {
            $amount = min($shipping, $remaining);
            $builder->product('Shipping', $amount, 1);
            $remaining -= $amount;
        }

        $tax = max(0, $pricing->taxTotal()) + max(0, (int) $this->cart->getCheckoutAttributeTax()->getAmount());

        if ($remaining > 0 && $tax > 0) {
            $amount = min($tax, $remaining);
            $builder->product('Tax', $amount, 1);
            $remaining -= $amount;
        }

        if ($remaining > 0) {
            $builder->product('Adjustments', $remaining, 1);
        }
    }

    /**
     * Add a cart item to the checkout builder.
     */
    private function addItemToCheckout(CheckoutBuilderContract $builder, LineItemInterface $item): void
    {
        // For gateways requiring pre-configured prices (like Stripe)
        // we look for a price_id in the item attributes.
        $metadata = $item->getLineItemMetadata();
        $priceId = $metadata['price_id'] ?? null;
        $quantity = (int) $item->getLineItemQuantity();

        if (is_string($priceId) && $priceId !== '') {
            $builder->price($priceId, $quantity);

            return;
        }

        $builder->price($item->getLineItemId(), $quantity);
    }
}
