<?php

declare(strict_types=1);

use AIArmada\Cart\Features\Snapshots\Models\CartSnapshot as Cart;
use AIArmada\FilamentCart\Widgets\AbandonedCartsWidget;
use Akaunting\Money\Money;

it('formats abandoned cart value from the snapshot subtotal column', function (): void {
    config()->set('cart.money.default_currency', 'USD');

    $cart = Cart::create([
        'identifier' => 'widget-cart',
        'instance' => 'default',
        'subtotal' => 4321,
        'metadata' => ['subtotal' => 999999],
    ]);

    $widget = new AbandonedCartsWidget;
    $method = (new ReflectionClass($widget))->getMethod('getCartValue');

    expect($method->invoke($widget, $cart))->toBe((string) Money::USD(4321));
});

it('searches only the displayed customer email from PostgreSQL JSONB metadata', function (): void {
    config()->set('cart.owner.enabled', false);

    $primary = Cart::create([
        'identifier' => 'email-primary',
        'instance' => 'default',
        'metadata' => ['customer_email' => 'Alice_%@example.com', 'email' => 'other@example.com'],
    ]);
    $secondary = Cart::create([
        'identifier' => 'email-secondary',
        'instance' => 'default',
        'metadata' => ['email' => 'alice@example.com'],
    ]);
    Cart::create([
        'identifier' => 'email-unrelated',
        'instance' => 'default',
        'metadata' => ['customer_email' => 'bob@example.com', 'note' => 'alice_%@example.com', 'email' => 'alice@example.com'],
    ]);

    $widget = new AbandonedCartsWidget;
    $method = new ReflectionMethod($widget, 'applyMetadataSearch');

    expect($method->invoke($widget, Cart::query(), 'ALICE')->orderBy('identifier')->pluck('id')->all())
        ->toBe([$primary->id, $secondary->id])
        ->and($method->invoke($widget, Cart::query(), '_%')->pluck('id')->all())->toBe([$primary->id]);
});
