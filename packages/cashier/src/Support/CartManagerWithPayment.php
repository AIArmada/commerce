<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Support;

use AIArmada\Cart\Cart;
use AIArmada\Cart\Runtime\CartManagerInterface;
use AIArmada\Cashier\Checkout\CartCheckoutBuilder;
use AIArmada\Cashier\GatewayManager;
use Illuminate\Database\Eloquent\Model;

final class CartManagerWithPayment implements CartManagerInterface
{
    private CartManagerInterface $cart;

    private function __construct(CartManagerInterface $cart)
    {
        $this->cart = $cart;
    }

    /**
     * @param  array<mixed>  $arguments
     */
    public function __call(string $method, array $arguments): mixed
    {
        return $this->cart->{$method}(...$arguments);
    }

    public static function fromCartManager(CartManagerInterface $cart): self
    {
        if ($cart instanceof self) {
            return $cart;
        }

        return new self($cart);
    }

    public function checkout(?string $identifier = null, ?string $gateway = null): CartCheckoutBuilder
    {
        $cart = $this->cart->getCurrentCart();

        if ($identifier !== null) {
            $cart = $cart->setIdentifier($identifier);
        }

        /** @var GatewayManager $gatewayManager */
        $gatewayManager = app(GatewayManager::class);

        $gatewayInstance = $gateway
            ? $gatewayManager->gateway($gateway)
            : $gatewayManager->gateway();

        return new CartCheckoutBuilder($cart, $gatewayInstance);
    }

    public function checkoutWithGateway(string $gateway, ?string $identifier = null): CartCheckoutBuilder
    {
        return $this->checkout($identifier, $gateway);
    }

    public function getCurrentCart(): Cart
    {
        return $this->cart->getCurrentCart();
    }

    public function getCartInstance(string $name, ?string $identifier = null): Cart
    {
        return $this->cart->getCartInstance($name, $identifier);
    }

    public function instance(): string
    {
        return $this->cart->instance();
    }

    public function setInstance(string $name): static
    {
        $this->cart->setInstance($name);

        return $this;
    }

    public function setIdentifier(string $identifier): static
    {
        $this->cart->setIdentifier($identifier);

        return $this;
    }

    public function forgetIdentifier(): static
    {
        $this->cart->forgetIdentifier();

        return $this;
    }

    public function forOwner(Model $owner): static
    {
        return new self($this->cart->forOwner($owner));
    }

    public function getOwnerType(): ?string
    {
        return $this->cart->getOwnerType();
    }

    public function getOwnerId(): string | int | null
    {
        return $this->cart->getOwnerId();
    }

    public function getById(string $uuid): ?Cart
    {
        return $this->cart->getById($uuid);
    }

    public function swap(string $oldIdentifier, string $newIdentifier, string $instance = 'default'): bool
    {
        return $this->cart->swap($oldIdentifier, $newIdentifier, $instance);
    }
}
