<?php

declare(strict_types=1);

use AIArmada\Cart\Events\CartCleared;
use AIArmada\Cart\Facades\Cart;
use Illuminate\Support\Facades\Event;

describe('CartCleared Event Dispatch', function (): void {
    beforeEach(function (): void {
        Event::fake();
        Cart::clear();
    });

    it('dispatches CartCleared event when clearing the cart', function (): void {
        Cart::add('item-1', 'Item 1', 100.00, 1);
        Cart::add('item-2', 'Item 2', 50.00, 2);

        Cart::clear();

        Event::assertDispatched(CartCleared::class, function (CartCleared $event) {
            return $event->cart instanceof AIArmada\Cart\Cart;
        });
    });

    it('dispatches CartCleared event even when cart is already empty', function (): void {
        Cart::clear();

        Event::assertDispatched(CartCleared::class);
    });

    it('includes correct data in CartCleared event', function (): void {
        Cart::add('item-1', 'Item 1', 100.00, 1);

        Cart::clear();

        Event::assertDispatched(CartCleared::class, function (CartCleared $event) {
            $data = $event->toArray();

            return isset($data['identifier']) &&
                   isset($data['instance_name']) &&
                   isset($data['timestamp']);
        });
    });
});
