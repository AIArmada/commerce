<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Reservations\EntryPoints\Listeners;

use AIArmada\Cart\Cart;
use AIArmada\Inventory\Features\Reservations\Persistence\InventoryAllocationService;
use AIArmada\Inventory\Features\Reservations\Queries\CartReservationIdentity;

final readonly class ReleaseInventoryOnCartClear
{
    public function __construct(
        private InventoryAllocationService $allocationService
    ) {}

    /**
     * Handle CartCleared event.
     */
    public function handleCleared(object $event): void
    {
        $this->releaseForCart($event);
    }

    /**
     * Handle CartDestroyed event.
     */
    public function handleDestroyed(object $event): void
    {
        $this->releaseForCart($event);
    }

    /**
     * Release allocations for a cart event.
     */
    private function releaseForCart(object $event): void
    {
        $cartId = $this->getCartIdentifier($event);

        if ($cartId !== null) {
            $this->allocationService->releaseAllForCart($cartId);
        }

        $cartReference = $this->getCartReference($event);

        if ($cartReference !== null) {
            $this->allocationService->releaseAllForCartReference($cartReference);
        }
    }

    /**
     * Extract cart identifier from event.
     */
    private function getCartIdentifier(object $event): ?string
    {
        foreach (['cartId', 'cart_id'] as $property) {
            if (isset($event->{$property}) && is_string($event->{$property}) && $event->{$property} !== '') {
                return $event->{$property};
            }
        }

        $cart = $event->cart ?? null;

        if ($cart instanceof Cart) {
            return CartReservationIdentity::fromCart($cart);
        }

        if (is_object($cart)) {
            $id = method_exists($cart, 'getId') ? $cart->getId() : null;

            if (is_string($id) && $id !== '') {
                return $id;
            }

            if (method_exists($cart, 'getIdentifier') && method_exists($cart, 'instance')) {
                $identifier = $cart->getIdentifier();
                $instance = $cart->instance();

                if (is_string($identifier) && $identifier !== '') {
                    return CartReservationIdentity::referenceFor(
                        $identifier,
                        is_string($instance) && $instance !== '' ? $instance : 'default',
                    );
                }
            }
        }

        return null;
    }

    private function getCartReference(object $event): ?string
    {
        $identifier = $event->identifier ?? null;
        $instance = $event->instance ?? null;

        if (is_string($identifier) && $identifier !== '') {
            $instanceName = is_string($instance) && $instance !== '' ? $instance : 'default';

            return CartReservationIdentity::referenceFor($identifier, $instanceName);
        }

        $cart = $event->cart ?? null;

        if ($cart instanceof Cart) {
            return CartReservationIdentity::referenceFromCart($cart);
        }

        if (is_object($cart) && method_exists($cart, 'getIdentifier') && method_exists($cart, 'instance')) {
            $identifier = $cart->getIdentifier();
            $instance = $cart->instance();

            if (is_string($identifier) && $identifier !== '') {
                return CartReservationIdentity::referenceFor(
                    $identifier,
                    is_string($instance) && $instance !== '' ? $instance : 'default',
                );
            }
        }

        return null;
    }
}
