<?php

declare(strict_types=1);

use AIArmada\Cart\Events\CartCleared;
use AIArmada\Cart\Facades\Cart;
use Illuminate\Support\Facades\Event;

describe('CartCleared Event Dispatch', function (): void {
    beforeEach(function (): void {
        Event::fake();
        Cart::clear();
        Event::fake();
    });

    it('dispatches CartCleared with the correct payload when clearing a populated cart', function (): void {
        Cart::add('item-1', 'Item 1', 100.00, 1);
        Cart::add('item-2', 'Item 2', 50.00, 2);

        $cart = Cart::getCurrentCart();

        Cart::clear();

        Event::assertDispatchedTimes(CartCleared::class, 1);
        Event::assertDispatched(CartCleared::class, function (CartCleared $event) use ($cart): bool {
            $data = $event->toArray();

            return $event->cart->getIdentifier() === $cart->getIdentifier()
                && $data['identifier'] === $cart->getIdentifier()
                && $data['instance_name'] === $cart->instance()
                && isset($data['timestamp']);
        });
    });

    it('dispatches CartCleared event even when cart is already empty', function (): void {
        Cart::clear();

        Event::assertDispatchedTimes(CartCleared::class, 1);
    });
});
