<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Support;

use AIArmada\Affiliates\AffiliatesServiceProvider;
use AIArmada\Affiliates\Features\Conversions\Api\CartConversionRecording;
use AIArmada\Cart\Cart;
use AIArmada\Cart\Runtime\CartManagerInterface;
use AIArmada\Cashier\Events\PaymentFailed;
use AIArmada\Cashier\Events\PaymentSucceeded;
use AIArmada\Inventory\Services\Stock\InventoryAllocationService;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\DB;

/**
 * Registers cart integration when aiarmada/cart is installed.
 *
 * Provides tight integration between cart and payment:
 * - Checkout orchestration (cart → payment → success/failure)
 * - Payment event handling (clear cart on success, release inventory on failure)
 * - Cart metadata preservation for payment context
 *
 * Octane safety: The extend() guard ($manager instanceof CartManagerWithPayment)
 * prevents re-wrapping on subsequent requests. Event listeners are registered
 * via config-gated closures and are safe for long-lived workers.
 */
final class CartIntegrationRegistrar
{
    public function __construct(
        private readonly Application $app,
        private readonly Dispatcher $events,
    ) {}

    public function register(): void
    {
        if (! interface_exists(CartManagerInterface::class)) {
            return;
        }

        if (! config('cashier.cart.enabled', true)) {
            return;
        }

        $this->registerPaymentListeners();
        $this->extendCartManager();
    }

    /**
     * Register listeners for payment events that affect cart.
     */
    private function registerPaymentListeners(): void
    {
        $this->events->listen(PaymentSucceeded::class, function (PaymentSucceeded $event): void {
            $this->handlePaymentSuccess($event);
        });

        // Handle payment failure (release inventory, etc.)
        if (config('cashier.cart.handle_failure', true)) {
            $this->events->listen(PaymentFailed::class, function (PaymentFailed $event): void {
                $this->handlePaymentFailure($event);
            });
        }
    }

    /**
     * Extend the cart manager with checkout capabilities.
     */
    private function extendCartManager(): void
    {
        // Add checkout macro to cart manager if configured
        if (! config('cashier.cart.register_checkout_macro', true)) {
            return;
        }

        $this->app->extend('cart', function (CartManagerInterface $manager): CartManagerInterface {
            if ($manager instanceof CartManagerWithPayment) {
                return $manager;
            }

            $proxy = CartManagerWithPayment::fromCartManager($manager);

            if (class_exists(\AIArmada\Cart\Facades\Cart::class)) {
                \AIArmada\Cart\Facades\Cart::clearResolvedInstance('cart');
            }

            return $proxy;
        });
    }

    /**
     * Handle successful payment - clear cart, commit inventory, fire events.
     */
    private function handlePaymentSuccess(PaymentSucceeded $event): void
    {
        $cartId = CartPaymentMetadata::extractCartId($event);

        if (! $cartId) {
            return;
        }

        DB::transaction(function () use ($cartId, $event): void {
            /** @var CartManagerInterface $cartManager */
            $cartManager = $this->app->make('cart');

            $cart = $cartManager->getById($cartId);
            $persistedCartId = $cart?->getId();

            if ($cart === null || ! $cart->exists() || $persistedCartId === null || mb_trim($persistedCartId) === '') {
                return;
            }

            if ($this->app->bound(InventoryAllocationService::class)) {
                $this->app->make(InventoryAllocationService::class)->commit(
                    mb_trim($persistedCartId),
                    CartPaymentMetadata::extractOrderId($event),
                );
            }

            // Record affiliate conversion if affiliates package is present
            if (class_exists(AffiliatesServiceProvider::class)) {
                $this->recordAffiliateConversion($cart, $event);
            }

            // Clear the cart
            if (config('cashier.cart.clear_on_success', true)) {
                $cart->destroy();
            }
        });
    }

    /**
     * Handle payment failure - release inventory, notify, etc.
     */
    private function handlePaymentFailure(PaymentFailed $event): void
    {
        $cartId = CartPaymentMetadata::extractCartId($event);

        if (! $cartId) {
            return;
        }

        /** @var CartManagerInterface $cartManager */
        $cartManager = $this->app->make('cart');
        $cart = $cartManager->getById($cartId);
        $persistedCartId = $cart?->getId();

        if ($cart === null || ! $cart->exists() || $persistedCartId === null || mb_trim($persistedCartId) === '') {
            return;
        }

        if (config('checkout.integrations.inventory.release_on_failure', true)) {
            $this->releaseInventoryAllocations(mb_trim($persistedCartId));
        }
    }

    private function releaseInventoryAllocations(string $cartId): void
    {
        if ($this->app->bound(InventoryAllocationService::class)) {
            $this->app->make(InventoryAllocationService::class)->releaseAllForCart($cartId);
        }
    }

    /**
     * Record affiliate conversion from cart.
     *
     * @param  Cart  $cart
     */
    private function recordAffiliateConversion(object $cart, PaymentSucceeded $event): void
    {
        if (! interface_exists(CartConversionRecording::class)) {
            return;
        }

        /** @var CartConversionRecording $recordAffiliateConversion */
        $recordAffiliateConversion = $this->app->make(CartConversionRecording::class);

        $amount = $event->payment->rawAmount();
        $currency = $event->payment->currency();

        /** @var Cart $cart */
        $recordAffiliateConversion->record($cart, [
            'external_reference' => CartPaymentMetadata::extractOrderId($event),
            'total' => $amount,
            'commission_currency' => $currency,
            'metadata' => [
                'payment_id' => $event->payment->id(),
                'gateway' => $event->payment->gateway(),
                'cart_id' => $cart->getId(),
            ],
        ]);
    }
}
