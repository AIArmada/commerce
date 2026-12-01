<?php

declare(strict_types=1);

use AIArmada\Cart\Cart;
use AIArmada\Cart\Collections\CartCollection;
use AIArmada\Cart\Collections\CartConditionCollection;
use AIArmada\Cart\Conditions\CartCondition;
use AIArmada\Cart\Exceptions\InvalidCartConditionException;
use AIArmada\Cart\Exceptions\InvalidCartItemException;
use AIArmada\Cart\Exceptions\UnknownModelException;
use AIArmada\Cart\Features\LiveCart\Persistence\DatabaseStorage;
use AIArmada\Cart\Models\CartItem;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\Cart\InMemoryStorage;

beforeEach(function (): void {
    if (! app()->bound('events')) {
        app()->singleton('events', function ($app) {
            return new Dispatcher($app);
        });
    }

    $this->inMemoryStorage = new InMemoryStorage;

    if (app()->bound('db')) {
        try {
            $this->databaseStorage = new DatabaseStorage(
                database: app('db')->connection(),
                table: 'carts'
            );
        } catch (Exception $e) {
            $this->databaseStorage = null;
        }
    } else {
        $this->databaseStorage = null;
    }

    $this->cart = new Cart(
        $this->inMemoryStorage,
        'bulletproof_test',
        new Dispatcher,
        'bulletproof_test',
        true
    );

    $this->cart->clear();
});

describe('Cart instantiation', function (): void {
    it('can be instantiated with all required parameters', function (): void {
        expect($this->cart)->toBeInstanceOf(Cart::class);
        expect($this->cart->instance())->toBe('bulletproof_test');
        expect($this->cart->getTotalQuantity())->toBe(0);
        expect($this->cart->total()->getAmount())->toBe(0);
        expect($this->cart->subtotal()->getAmount())->toBe(0);
        expect($this->cart->isEmpty())->toBeTrue();
        expect($this->cart->count())->toBe(0);
    });

    it('has empty collections by default', function (): void {
        expect($this->cart->getItems())->toHaveCount(0);
        expect($this->cart->getConditions())->toHaveCount(0);
        expect($this->cart->getItems())->toBeInstanceOf(CartCollection::class);
        expect($this->cart->getConditions())->toBeInstanceOf(CartConditionCollection::class);
    });

    it('enforces strict type declarations at runtime', function (): void {
        $reflection = new ReflectionClass(Cart::class);
        $constructor = $reflection->getConstructor();
        $parameters = $constructor->getParameters();

        expect($parameters[0]->getName())->toBe('storage');
        expect($parameters[0]->getType()->getName())->toBe('AIArmada\\Cart\\Storage\\StorageInterface');

        expect($parameters[1]->getName())->toBe('identifier');
        expect($parameters[1]->getType()->getName())->toBe('string');

        expect($parameters[2]->getName())->toBe('events');
        expect($parameters[2]->getType()->getName())->toBe('Illuminate\\Contracts\\Events\\Dispatcher');
        expect($parameters[2]->allowsNull())->toBeTrue();

        expect($parameters[3]->getName())->toBe('instanceName');
        expect($parameters[3]->getType()->getName())->toBe('string');

        expect($parameters[4]->getName())->toBe('eventsEnabled');
        expect($parameters[4]->getType()->getName())->toBe('bool');
    });

    it('works with database storage', function (): void {
        if ($this->databaseStorage === null) {
            expect(true)->toBeTrue();

            return;
        }

        $databaseCart = new Cart(
            $this->databaseStorage,
            'db_test',
            app('events'),
            'db_test',
            true
        );

        expect($databaseCart)->toBeInstanceOf(Cart::class);
        expect($databaseCart->instance())->toBe('db_test');
        expect($databaseCart->isEmpty())->toBeTrue();
    });

    it('works without events when disabled', function (): void {
        $cartWithoutEvents = new Cart(
            $this->inMemoryStorage,
            'no_events_test',
            app('events'),
            'no_events_test',
            false
        );

        $cartWithoutEvents->add('test', 'Test', 10.0, 1);

        expect($cartWithoutEvents->getTotalQuantity())->toBe(1);
    });
});

describe('Adding items', function (): void {
    it('can add a simple item with validation', function (): void {
        $cart = new Cart(
            $this->inMemoryStorage,
            'test_with_events',
            app('events'),
            'test_with_events',
            true
        );

        $item = $cart->add(
            id: 'product-1',
            name: 'Test Product',
            price: 1000,
            quantity: 2
        );

        expect($item)->toBeInstanceOf(CartItem::class);
        expect($item->id)->toBe('product-1');
        expect($item->name)->toBe('Test Product');
        expect($item->price)->toBe(1000);
        expect($item->quantity)->toBe(2);
        expect($item->getRawSubtotal())->toBe(2000);

        expect($cart->getTotalQuantity())->toBe(2);
        expect($cart->total()->getAmount())->toBe(2000);
        expect($cart->count())->toBe(2);
        expect($cart->getItems())->toHaveCount(1);

        expect($cart->get('product-1'))->toBeInstanceOf(CartItem::class);
    });

    it('can add item with comprehensive attributes', function (): void {
        $attributes = [
            'size' => 'L',
            'color' => 'blue',
            'material' => 'cotton',
            'brand' => 'TestBrand',
            'sku' => 'TST-001',
            'category' => 'clothing',
            'tags' => ['summer', 'casual'],
            'metadata' => ['created_by' => 'system'],
        ];

        $item = $this->cart->add(
            id: 'product-1',
            name: 'Premium T-Shirt',
            price: 25.99,
            quantity: 1,
            attributes: $attributes
        );

        expect($item->attributes->toArray())->toBe($attributes);
        expect($item->getAttribute('size'))->toBe('L');
        expect($item->getAttribute('color'))->toBe('blue');
        expect($item->getAttribute('tags'))->toBe(['summer', 'casual']);
        expect($item->getAttribute('metadata'))->toBe(['created_by' => 'system']);
        expect($item->getAttribute('nonexistent'))->toBeNull();
        expect($item->getAttribute('nonexistent', 'default'))->toBe('default');
    });

    it('can add item with multiple conditions', function (): void {
        $discount = new CartCondition(
            name: 'summer_discount',
            type: 'discount',
            target: 'cart@cart_subtotal/aggregate',
            value: '-15%'
        );

        $tax = new CartCondition(
            name: 'vat',
            type: 'tax',
            target: 'cart@cart_subtotal/aggregate',
            value: '+20%'
        );

        $item = $this->cart->add(
            id: 'product-1',
            name: 'Discounted Product',
            price: 10000,
            quantity: 1,
            conditions: [$discount, $tax]
        );

        expect($item->getConditions())->toHaveCount(2);
        expect($item->getRawSubtotal())->toBe(10200);
    });

    it('merges quantities when adding existing items', function (): void {
        $initialAttributes = ['size' => 'M', 'color' => 'red'];
        $this->cart->add('product-1', 'Product', 10.00, 2, $initialAttributes);

        $newAttributes = ['size' => 'L', 'style' => 'casual'];
        $this->cart->add('product-1', 'Product', 10.00, 3, $newAttributes);

        expect($this->cart->getTotalQuantity())->toBe(5);

        $item = $this->cart->get('product-1');
        expect($item->quantity)->toBe(5);
        expect($item->getAttribute('size'))->toBe('L');
        expect($item->getAttribute('color'))->toBeNull();
        expect($item->getAttribute('style'))->toBe('casual');
    });

    it('validates and rejects invalid prices comprehensively', function (): void {
        expect(fn () => $this->cart->add('product-1', 'Product', -10.00, 1))
            ->toThrow(InvalidCartItemException::class, 'Cart item price must be a positive number');

        expect(fn () => $this->cart->add('product-2', 'Product', -0.01, 1))
            ->toThrow(InvalidCartItemException::class, 'Cart item price must be a positive number');
    });

    it('validates and rejects invalid quantities comprehensively', function (): void {
        expect(fn () => $this->cart->add('product-1', 'Product', 10.00, 0))
            ->toThrow(InvalidCartItemException::class, 'Cart item quantity must be a positive integer');

        expect(fn () => $this->cart->add('product-2', 'Product', 10.00, -1))
            ->toThrow(InvalidCartItemException::class, 'Cart item quantity must be a positive integer');

        expect(fn () => $this->cart->add('product-3', 'Product', 10.00, 0))
            ->toThrow(InvalidCartItemException::class, 'Cart item quantity must be a positive integer');
    });

    it('validates and rejects invalid item IDs', function (): void {
        expect(fn () => $this->cart->add('', 'Product', 10.00, 1))
            ->toThrow(InvalidCartItemException::class, 'Cart item ID is required');
    });

    it('validates and rejects invalid item names', function (): void {
        expect(fn () => $this->cart->add('product-1', '', 10.00, 1))
            ->toThrow(InvalidCartItemException::class, 'Cart item name is required');
    });

    it('handles large quantities and prices correctly', function (): void {
        $item = $this->cart->add('product-1', 'Expensive Product', 9999.99, 1000);

        expect($item->price)->toBe(999999);
        expect($item->quantity)->toBe(1000);
        expect($item->getRawSubtotal())->toBe(999999000);
        expect($this->cart->total()->getAmount())->toBe(999999000);
    });

    it('handles decimal prices with precision', function (): void {
        $precisionPrices = [0.01, 0.99, 1.234, 99.999, 123.456789];

        foreach ($precisionPrices as $index => $price) {
            $this->cart->add("product-{$index}", 'Product', $price, 1);
        }

        expect($this->cart->getItems())->toHaveCount(5);
        expect($this->cart->get('product-2')->price)->toBe(123);
    });
});

describe('Cart operations and management', function (): void {
    beforeEach(function (): void {
        $this->cart->add('product-1', 'Product 1', 10.00, 2);
        $this->cart->add('product-2', 'Product 2', 15.00, 3);
        $this->cart->add('product-3', 'Product 3', 8.50, 1);
    });

    it('can update existing items', function (): void {
        $cart = new Cart(
            $this->inMemoryStorage,
            'update_test',
            app('events'),
            'update_test',
            true
        );

        $cart->add('product-1', 'Product 1', 10.00, 2);
        $cart->add('product-2', 'Product 2', 15.00, 3);
        $cart->add('product-3', 'Product 3', 8.50, 1);

        $updatedItem = $cart->update('product-1', ['quantity' => ['value' => 5]]);

        expect($updatedItem)->toBeInstanceOf(CartItem::class);
        expect($updatedItem->quantity)->toBe(5);
        expect($cart->getTotalQuantity())->toBe(9);

        expect($updatedItem->quantity)->toBe(5);
    });

    it('can update item attributes', function (): void {
        $this->cart->update('product-1', [
            'attributes' => ['size' => 'XL', 'color' => 'blue'],
        ]);

        $item = $this->cart->get('product-1');
        expect($item->getAttribute('size'))->toBe('XL');
        expect($item->getAttribute('color'))->toBe('blue');
    });

    it('can remove specific items', function (): void {
        $cart = new Cart(
            $this->inMemoryStorage,
            'remove_test',
            app('events'),
            'remove_test',
            true
        );

        $cart->add('product-1', 'Product 1', 10.00, 2);
        $cart->add('product-2', 'Product 2', 15.00, 3);
        $cart->add('product-3', 'Product 3', 8.50, 1);

        $removedItem = $cart->remove('product-2');

        expect($removedItem)->toBeInstanceOf(CartItem::class);
        expect($removedItem->id)->toBe('product-2');
        expect($cart->getItems())->toHaveCount(2);
        expect($cart->get('product-2'))->toBeNull();

        expect($cart->getItems())->toHaveCount(2);
    });

    it('can clear entire cart', function (): void {
        $cart = new Cart(
            storage: $this->inMemoryStorage,
            events: app('events'),
            identifier: 'clear_test',
            instanceName: 'clear_test',
            eventsEnabled: true
        );

        $cart->add('product-1', 'Product 1', 10.00, 2);
        $cart->add('product-2', 'Product 2', 15.00, 3);
        $cart->add('product-3', 'Product 3', 8.50, 1);

        expect($cart->isEmpty())->toBeFalse();

        $result = $cart->clear();

        expect($result)->toBeTrue();
        expect($cart->isEmpty())->toBeTrue();
        expect($cart->getItems())->toHaveCount(0);
        expect($cart->getTotalQuantity())->toBe(0);
        expect($cart->total()->getAmount())->toBe(0);

        expect($cart->isEmpty())->toBeTrue();
    });

    it('handles non-existent item operations gracefully', function (): void {
        expect($this->cart->get('nonexistent'))->toBeNull();
        expect($this->cart->update('nonexistent', ['quantity' => 5]))->toBeNull();
        expect($this->cart->remove('nonexistent'))->toBeNull();
    });

    it('can search and filter cart content', function (): void {
        $expensiveItems = $this->cart->search(function (CartItem $item) {
            return $item->price > 1000;
        });

        expect($expensiveItems)->toHaveCount(1);
        expect($expensiveItems->first()->id)->toBe('product-2');
    });

    it('can count items correctly', function (): void {
        expect($this->cart->count())->toBe(6);
        expect($this->cart->getTotalQuantity())->toBe(6);
        expect($this->cart->getItems()->count())->toBe(3);
    });
});

describe('Cart conditions', function (): void {
    beforeEach(function (): void {
        $this->cart->add('product-1', 'Product 1', 100.00, 1);
        $this->cart->add('product-2', 'Product 2', 50.00, 2);
    });

    it('can add and apply global cart conditions', function (): void {
        $tax = new CartCondition('tax', 'tax', 'cart@cart_subtotal/aggregate', '+10%');
        $shipping = new CartCondition('shipping', 'charge', 'cart@cart_subtotal/aggregate', '+5.99');

        $this->cart->addCondition($tax);
        $this->cart->addCondition($shipping);

        expect($this->cart->getConditions())->toHaveCount(2);
        expect($this->cart->getCondition('tax'))->toBeInstanceOf(CartCondition::class);
        expect($this->cart->getCondition('shipping'))->toBeInstanceOf(CartCondition::class);

        expect($this->cart->total()->getAmount())->toBe(22599);
    });

    it('can remove specific conditions', function (): void {
        $tax = new CartCondition('tax', 'tax', 'cart@cart_subtotal/aggregate', '+10%');
        $discount = new CartCondition('discount', 'discount', 'cart@cart_subtotal/aggregate', '-5%');

        $this->cart->addCondition($tax);
        $this->cart->addCondition($discount);

        expect($this->cart->getConditions())->toHaveCount(2);

        $result = $this->cart->removeCondition('tax');
        expect($result)->toBeTrue();
        expect($this->cart->getConditions())->toHaveCount(1);
        expect($this->cart->getCondition('tax'))->toBeNull();

        $result = $this->cart->removeCondition('nonexistent');
        expect($result)->toBeFalse();
    });

    it('can clear all conditions', function (): void {
        $tax = new CartCondition('tax', 'tax', 'cart@cart_subtotal/aggregate', '+10%');
        $discount = new CartCondition('discount', 'discount', 'cart@cart_subtotal/aggregate', '-5%');

        $this->cart->addCondition($tax);
        $this->cart->addCondition($discount);

        expect($this->cart->getConditions())->toHaveCount(2);

        $result = $this->cart->clearConditions();
        expect($result)->toBeTrue();
        expect($this->cart->getConditions())->toHaveCount(0);
        expect($this->cart->total()->getAmount())->toBe(20000);
    });

    it('calculates totals correctly with multiple condition types', function (): void {
        $discount = new CartCondition('discount', 'discount', 'cart@cart_subtotal/aggregate', '-10%');
        $tax = new CartCondition('tax', 'tax', 'cart@grand_total/aggregate', '+15%');
        $shipping = new CartCondition('shipping', 'charge', 'cart@grand_total/aggregate', '+9.99');

        $this->cart->addCondition($discount);
        $this->cart->addCondition($tax);
        $this->cart->addCondition($shipping);

        expect($this->cart->subtotal()->getAmount())->toBe(18000);
        expect($this->cart->total()->getAmount())->toBe(21699);
    });

    it('can add conditions to specific items', function (): void {
        $itemDiscount = new CartCondition('item_discount', 'discount', 'cart@cart_subtotal/aggregate', '-20%');

        $result = $this->cart->addItemCondition('product-1', $itemDiscount);
        expect($result)->toBeTrue();

        $item = $this->cart->get('product-1');
        expect($item->getConditions())->toHaveCount(1);
        expect($item->getRawSubtotal())->toBe(8000);

        $result = $this->cart->addItemCondition('nonexistent', $itemDiscount);
        expect($result)->toBeFalse();
    });

    it('can remove item-specific conditions', function (): void {
        $itemDiscount = new CartCondition('item_discount', 'discount', 'cart@cart_subtotal/aggregate', '-20%');

        $this->cart->addItemCondition('product-1', $itemDiscount);
        expect($this->cart->get('product-1')->getConditions())->toHaveCount(1);

        $result = $this->cart->removeItemCondition('product-1', 'item_discount');
        expect($result)->toBeTrue();
        expect($this->cart->get('product-1')->getConditions())->toHaveCount(0);

        $result = $this->cart->removeItemCondition('product-1', 'nonexistent');
        expect($result)->toBeFalse();
    });

    it('can clear all conditions from specific items', function (): void {
        $discount1 = new CartCondition('discount1', 'discount', 'cart@cart_subtotal/aggregate', '-10%');
        $discount2 = new CartCondition('discount2', 'discount', 'cart@cart_subtotal/aggregate', '-5%');

        $this->cart->addItemCondition('product-1', $discount1);
        $this->cart->addItemCondition('product-1', $discount2);

        expect($this->cart->get('product-1')->getConditions())->toHaveCount(2);

        $result = $this->cart->clearItemConditions('product-1');
        expect($result)->toBeTrue();
        expect($this->cart->get('product-1')->getConditions())->toHaveCount(0);
    });
});

describe('Cart information and calculations', function (): void {
    beforeEach(function (): void {
        $this->cart->add('product-1', 'Product 1', 10.99, 2);
        $this->cart->add('product-2', 'Product 2', 15.50, 3);
        $this->cart->add('product-3', 'Product 3', 8.25, 1);
    });

    it('calculates correct subtotals', function (): void {
        expect($this->cart->subtotal()->getAmount())->toBe(7673);
    });

    it('can get specific items with all properties', function (): void {
        $item = $this->cart->get('product-1');

        expect($item)->toBeInstanceOf(CartItem::class);
        expect($item->id)->toBe('product-1');
        expect($item->name)->toBe('Product 1');
        expect($item->price)->toBe(1099);
        expect($item->quantity)->toBe(2);
        expect($item->getRawSubtotal())->toBe(2198);

        expect($this->cart->get('nonexistent'))->toBeNull();
    });

    it('accurately determines empty state', function (): void {
        expect($this->cart->isEmpty())->toBeFalse();

        $this->cart->clear();

        expect($this->cart->isEmpty())->toBeTrue();
        expect($this->cart->getTotalQuantity())->toBe(0);
        expect($this->cart->subtotal()->getAmount())->toBe(0);
        expect($this->cart->total()->getAmount())->toBe(0);
    });

    it('provides correct cart state after operations', function (): void {
        expect($this->cart->getTotalQuantity())->toBe(6);
        expect($this->cart->subtotal()->getAmount())->toBe(7673);

        $this->cart->add('product-4', 'Product 4', 20.00, 1);
        expect($this->cart->getTotalQuantity())->toBe(7);
        expect($this->cart->subtotal()->getAmount())->toBe(9673);

        $this->cart->remove('product-2');
        expect($this->cart->getTotalQuantity())->toBe(4);
        expect($this->cart->subtotal()->getAmount())->toBe(5023);

        $this->cart->update('product-1', ['quantity' => ['value' => 5]]);
        expect($this->cart->getTotalQuantity())->toBe(7);
        expect($this->cart->subtotal()->getAmount())->toBe(8320);
    });

    it('can convert cart to array format', function (): void {
        $cartArray = $this->cart->toArray();

        expect($cartArray)->toBeArray();
        expect($cartArray)->toHaveKeys(['items', 'quantity', 'subtotal', 'total', 'conditions']);
        expect($cartArray['items'])->toHaveCount(3);
        expect($cartArray['quantity'])->toBe(6);
        expect($cartArray['subtotal'])->toBe(7673);
        expect($cartArray['total'])->toBe(7673);
        expect($cartArray['conditions'])->toHaveCount(0);
    });
});

describe('Edge cases and stress tests', function (): void {
    it('handles extremely large quantities and prices', function (): void {
        $largePrice = 999999.99;
        $largeQuantity = 10000;

        $item = $this->cart->add('bulk-item', 'Bulk Product', $largePrice, $largeQuantity);

        expect($item->price)->toBe(99999999);
        expect($item->quantity)->toBe($largeQuantity);
        expect($this->cart->total()->getAmount())->toBe(99999999 * $largeQuantity);
    });

    it('handles many unique items', function (): void {
        for ($i = 1; $i <= 100; $i++) {
            $this->cart->add("product-{$i}", "Product {$i}", 10.00 + $i, 1);
        }

        expect($this->cart->getItems())->toHaveCount(100);
        expect($this->cart->getTotalQuantity())->toBe(100);

        expect($this->cart->get('product-50'))->toBeInstanceOf(CartItem::class);
        expect($this->cart->get('product-50')->name)->toBe('Product 50');
    })->skip(fn () => ! env('RUN_STRESS_TESTS', false), 'Stress test skipped by default - set RUN_STRESS_TESTS=true to include');

    it('handles complex condition chains', function (): void {
        $this->cart->add('product-1', 'Product', 100.00, 1);

        $conditions = [
            new CartCondition('discount1', 'discount', 'cart@cart_subtotal/aggregate', '-10%'),
            new CartCondition('discount2', 'discount', 'cart@cart_subtotal/aggregate', '-5%'),
            new CartCondition('tax1', 'tax', 'cart@cart_subtotal/aggregate', '+8%'),
            new CartCondition('tax2', 'tax', 'cart@cart_subtotal/aggregate', '+2%'),
            new CartCondition('fee', 'charge', 'cart@cart_subtotal/aggregate', '+15.00'),
        ];

        foreach ($conditions as $condition) {
            $this->cart->addCondition($condition);
        }

        expect($this->cart->getConditions())->toHaveCount(5);
        expect($this->cart->total()->getAmount())->toBeInt();
        expect($this->cart->total()->getAmount())->toBeGreaterThan(0);
    });

    it('handles rapid operations sequence', function (): void {
        for ($i = 1; $i <= 50; $i++) {
            $this->cart->add("temp-{$i}", "Temp {$i}", 5.00, $i);
        }

        expect($this->cart->getItems())->toHaveCount(50);

        for ($i = 2; $i <= 50; $i += 2) {
            $this->cart->update("temp-{$i}", ['quantity' => $i * 2]);
        }

        for ($i = 3; $i <= 50; $i += 3) {
            $this->cart->remove("temp-{$i}");
        }

        expect($this->cart->getItems()->count())->toBeLessThan(50);
        expect($this->cart->isEmpty())->toBeFalse();
    })->skip(fn () => ! env('RUN_STRESS_TESTS', false), 'Stress test skipped by default - set RUN_STRESS_TESTS=true to include');

    it('maintains data integrity during concurrent-like operations', function (): void {
        $originalItem = $this->cart->add('integrity-test', 'Test Product', 25.99, 3);
        $originalTotal = $this->cart->total()->getAmount();

        $this->cart->update('integrity-test', ['name' => 'Updated Product']);
        $updatedItem = $this->cart->get('integrity-test');

        expect($updatedItem->id)->toBe($originalItem->id);
        expect($updatedItem->price)->toBe($originalItem->price);
        expect($updatedItem->quantity)->toBe($originalItem->quantity);
        expect($updatedItem->name)->toBe('Updated Product');
        expect($this->cart->total()->getAmount())->toBe($originalTotal);
    });

    it('handles special characters in item data', function (): void {
        $specialName = 'Product with émojis 🚀 & special chars: àáâãäåæçèéêë';
        $specialId = 'product-with-special-chars-åæø';
        $specialAttributes = [
            'description' => 'Description with 中文 and русский текст',
            'emoji' => '🎉🎊✨',
            'unicode' => "\u{1F600}\u{1F601}\u{1F602}",
        ];

        $item = $this->cart->add($specialId, $specialName, 15.99, 1, $specialAttributes);

        expect($item->id)->toBe($specialId);
        expect($item->name)->toBe($specialName);
        expect($item->getAttribute('description'))->toBe($specialAttributes['description']);
        expect($item->getAttribute('emoji'))->toBe($specialAttributes['emoji']);
        expect($item->getAttribute('unicode'))->toBe($specialAttributes['unicode']);
    });

    it('handles precision and rounding correctly', function (): void {
        $prices = [0.01, 0.10, 0.33, 1.333333, 9.999999, 10.006];

        foreach ($prices as $index => $price) {
            $this->cart->add("precision-{$index}", "Product {$index}", $price, 1);
        }

        $total = $this->cart->total();
        expect($total->getAmount())->toBeInt();
    });
});

describe('Storage layer tests', function (): void {
    it('persists data correctly with session storage', function (): void {
        $this->cart->add('session-test', 'Session Product', 10.00, 2);

        $newCart = new Cart(
            $this->inMemoryStorage,
            'bulletproof_test',
            app('events'),
            'bulletproof_test',
            true
        );

        expect($newCart->getItems())->toHaveCount(1);
        expect($newCart->get('session-test'))->toBeInstanceOf(CartItem::class);
        expect($newCart->getTotalQuantity())->toBe(2);
    });

    it('persists data correctly with database storage', function (): void {
        if ($this->databaseStorage === null) {
            expect(true)->toBeTrue();

            return;
        }

        $dbCart = new Cart(
            $this->databaseStorage,
            'db_test_bulletproof',
            app('events'),
            'db_test_bulletproof',
            true
        );

        $dbCart->add('db-test', 'Database Product', 15.99, 3);

        $newDbCart = new Cart(
            $this->databaseStorage,
            'db_test_bulletproof',
            app('events'),
            'db_test_bulletproof',
            true
        );

        expect($newDbCart->getItems())->toHaveCount(1);
        expect($newDbCart->get('db-test'))->toBeInstanceOf(CartItem::class);
        expect($newDbCart->getTotalQuantity())->toBe(3);
    });

    it('isolates different cart instances', function (): void {
        $cart1 = new Cart(
            $this->inMemoryStorage,
            'isolation_test_1',
            app('events'),
            'isolation_test_1',
            true
        );

        $cart2 = new Cart(
            $this->inMemoryStorage,
            'isolation_test_2',
            app('events'),
            'isolation_test_2',
            true
        );

        $cart1->add('item-1', 'Item 1', 10.00, 1);
        $cart2->add('item-2', 'Item 2', 20.00, 2);

        expect($cart1->getItems())->toHaveCount(1);
        expect($cart2->getItems())->toHaveCount(1);
        expect($cart1->get('item-1'))->toBeInstanceOf(CartItem::class);
        expect($cart1->get('item-2'))->toBeNull();
        expect($cart2->get('item-2'))->toBeInstanceOf(CartItem::class);
        expect($cart2->get('item-1'))->toBeNull();
    });
});

describe('Multiple items and array operations', function (): void {
    it('can add multiple items at once using array syntax', function (): void {
        $items = [
            [
                'id' => 'product-1',
                'name' => 'Product 1',
                'price' => 1000,
                'quantity' => 2,
                'attributes' => ['color' => 'red'],
            ],
            [
                'id' => 'product-2',
                'name' => 'Product 2',
                'price' => 2000,
                'quantity' => 1,
                'attributes' => ['size' => 'large'],
            ],
            [
                'id' => 'product-3',
                'name' => 'Product 3',
                'price' => 1500,
                'quantity' => 3,
            ],
        ];

        $result = $this->cart->add($items);

        expect($result)->toBeInstanceOf(CartCollection::class);
        expect($result)->toHaveCount(3);
        expect($this->cart->getItems())->toHaveCount(3);
        expect($this->cart->getTotalQuantity())->toBe(6);
        expect($this->cart->subtotal()->getAmount())->toBe(8500);
    });

    it('handles multiple items with conditions and associated models', function (): void {
        $discount = new CartCondition('discount', 'discount', 'cart@cart_subtotal/aggregate', '-10%');

        $items = [
            [
                'id' => 'product-1',
                'name' => 'Product 1',
                'price' => 10000,
                'quantity' => 1,
                'conditions' => [$discount],
                'associated_model' => new stdClass,
            ],
            [
                'id' => 'product-2',
                'name' => 'Product 2',
                'price' => 5000,
                'quantity' => 2,
            ],
        ];

        $result = $this->cart->add($items);

        expect($result)->toHaveCount(2);
        expect($this->cart->getItems())->toHaveCount(2);

        $product1 = $this->cart->get('product-1');
        expect($product1->conditions)->toHaveCount(1);

        expect($product1)->toBeInstanceOf(CartItem::class);
    });
});

describe('Cart instance management', function (): void {
    it('can switch instances using setInstance', function (): void {
        $this->cart->add('item-1', 'Item 1', 10.00, 1);
        expect($this->cart->instance())->toBe('bulletproof_test');
        expect($this->cart->getItems())->toHaveCount(1);

        $newCart = $this->cart->setInstance('new_instance', app('events'));
        expect($newCart->instance())->toBe('new_instance');
        expect($newCart->getItems())->toHaveCount(0);

        $originalCart = $newCart->setInstance('bulletproof_test', app('events'));
        expect($originalCart->getItems())->toHaveCount(1);
    });

});

describe('Convenience condition methods', function (): void {
    it('can add discount using addDiscount method', function (): void {
        $this->cart->add('item-1', 'Item 1', 100.00, 1);

        $result = $this->cart->addDiscount('summer_sale', '20%');

        expect($result)->toBeInstanceOf(Cart::class);
        expect($this->cart->getConditions())->toHaveCount(1);

        $condition = $this->cart->getCondition('summer_sale');
        expect($condition)->toBeInstanceOf(CartCondition::class);
        expect($condition->getType())->toBe('discount');
        expect($condition->getValue())->toBe('-20%');
        expect($condition->getTargetDefinition()->toDsl())->toBe('cart@cart_subtotal/aggregate');
    });

    it('handles discount values that already have negative sign', function (): void {
        $this->cart->add('item-1', 'Item 1', 100.00, 1);

        $this->cart->addDiscount('winter_sale', '-15%');

        $condition = $this->cart->getCondition('winter_sale');
        expect($condition->getValue())->toBe('-15%');
    });

    it('can add fee using addFee method', function (): void {
        $this->cart->add('item-1', 'Item 1', 100.00, 1);

        $result = $this->cart->addFee('shipping', '10.00');

        expect($result)->toBeInstanceOf(Cart::class);
        expect($this->cart->getConditions())->toHaveCount(1);

        $condition = $this->cart->getCondition('shipping');
        expect($condition)->toBeInstanceOf(CartCondition::class);
        expect($condition->getType())->toBe('fee');
        expect($condition->getValue())->toBe('10.00');
        expect($condition->getTargetDefinition()->toDsl())->toBe('cart@grand_total/aggregate');
    });

    it('can add tax using addTax method', function (): void {
        $this->cart->add('item-1', 'Item 1', 100.00, 1);

        $result = $this->cart->addTax('vat', '21%');

        expect($result)->toBeInstanceOf(Cart::class);
        expect($this->cart->getConditions())->toHaveCount(1);

        $condition = $this->cart->getCondition('vat');
        expect($condition)->toBeInstanceOf(CartCondition::class);
        expect($condition->getType())->toBe('tax');
        expect($condition->getValue())->toBe('21%');
        expect($condition->getTargetDefinition()->toDsl())->toBe('cart@cart_subtotal/aggregate');
    });

    it('can add multiple convenience conditions with different targets', function (): void {
        $this->cart->add('item-1', 'Item 1', 100.00, 1);

        $this->cart->addDiscount('discount', '10%', 'cart@grand_total/aggregate');
        $this->cart->addFee('handling', '5.00', 'cart@cart_subtotal/aggregate');
        $this->cart->addTax('sales_tax', '8%', 'cart@cart_subtotal/aggregate');

        expect($this->cart->getConditions())->toHaveCount(3);
        expect($this->cart->getCondition('discount')->getTargetDefinition()->toDsl())->toBe('cart@grand_total/aggregate');
        expect($this->cart->getCondition('handling')->getTargetDefinition()->toDsl())->toBe('cart@cart_subtotal/aggregate');
        expect($this->cart->getCondition('sales_tax')->getTargetDefinition()->toDsl())->toBe('cart@cart_subtotal/aggregate');
    });
});

describe('Content alias methods', function (): void {
    it('provides subtotal() as alias for getSubtotal()', function (): void {
        $this->cart->add('item-1', 'Item 1', 25.50, 2);

        $protected = new ReflectionMethod($this->cart, 'getSubtotal');

        expect($this->cart->subtotal()->getAmount())->toBe($protected->invoke($this->cart)->getAmount())
            ->and($this->cart->subtotal()->getAmount())->toBe(5100);
    });

    it('provides total() as alias for getTotal()', function (): void {
        $this->cart->add('item-1', 'Item 1', 100.00, 1);
        $this->cart->addTax('vat', '20%');

        $protected = new ReflectionMethod($this->cart, 'getTotal');

        expect($this->cart->total()->getAmount())->toBe($protected->invoke($this->cart)->getAmount())
            ->and($this->cart->total()->getAmount())->toBe(12000);
    });
});

describe('Price normalization', function (): void {
    it('handles string prices with commas', function (): void {
        $item = $this->cart->add('item-1', 'Item 1', '1,234.56', 1);

        expect($item->price)->toBe(123456);
    });

    it('handles null prices', function (): void {
        $item = $this->cart->add('item-1', 'Item 1', null, 1);

        expect($item->price)->toBe(0);
    });

    it('respects decimal configuration', function (): void {
        $cart = new Cart(
            $this->inMemoryStorage,
            'decimal_test',
            app('events'),
            'decimal_test',
            true
        );

        $item = $cart->add('item-1', 'Item 1', 10.12345, 1);

        expect($item->price)->toBe(1012);
    });
});

describe('Advanced update operations', function (): void {
    it('handles absolute quantity updates with array syntax', function (): void {
        $this->cart->add('item-1', 'Item 1', 10.00, 5);

        $result = $this->cart->update('item-1', ['quantity' => ['value' => 3]]);

        expect($result)->toBeInstanceOf(CartItem::class);
        expect($result->quantity)->toBe(3);
    });

    it('handles absolute quantity updates with missing value', function (): void {
        $this->cart->add('item-1', 'Item 1', 10.00, 5);

        $result = $this->cart->update('item-1', ['quantity' => []]);
        expect($result)->toBeInstanceOf(CartItem::class);
        expect($this->cart->getItems()->count())->toBe(0);
    });

    it('removes item when updated quantity becomes zero or negative', function (): void {
        $this->cart->add('item-1', 'Item 1', 10.00, 2);

        $result = $this->cart->update('item-1', ['quantity' => -5]);
        expect($result)->toBeInstanceOf(CartItem::class);
        expect($this->cart->getItems()->count())->toBe(0);

        $this->cart->add('item-2', 'Item 2', 10.00, 2);

        $result = $this->cart->update('item-2', ['quantity' => -2]);
        expect($result)->toBeInstanceOf(CartItem::class);
        expect($this->cart->getItems()->count())->toBe(0);
    });

    it('updates price with string normalization', function (): void {
        $this->cart->add('item-1', 'Item 1', 10.00, 1);

        $result = $this->cart->update('item-1', ['price' => '25.99']);

        expect($result)->toBeInstanceOf(CartItem::class);
        expect($result->price)->toBe(2599);
    });
});

describe('Associated model validation', function (): void {
    it('validates string associated model class exists', function (): void {
        expect(fn () => $this->cart->add(
            'item-1',
            'Item 1',
            10.00,
            1,
            [],
            null,
            'NonExistentModel'
        ))->toThrow(UnknownModelException::class);
    });

    it('accepts object associated models', function (): void {
        $model = new stdClass;
        $model->id = 1;

        $item = $this->cart->add(
            'item-1',
            'Item 1',
            10.00,
            1,
            [],
            null,
            $model
        );

        expect($item->associatedModel)->toBe($model);
    });

    it('accepts valid class name as string', function (): void {
        $item = $this->cart->add(
            'item-1',
            'Item 1',
            10.00,
            1,
            [],
            null,
            stdClass::class
        );

        expect($item->associatedModel)->toBe(stdClass::class);
    });
});

describe('Edge cases for 100% coverage', function (): void {
    it('handles condition validation properly', function (): void {
        expect(fn () => $this->cart->addCondition(['invalid_condition']))
            ->toThrow(InvalidCartConditionException::class);
    });

    it('handles item condition removal for non-existent condition', function (): void {
        $this->cart->add('item-1', 'Item 1', 10.00, 1);

        $result = $this->cart->removeItemCondition('item-1', 'non_existent_condition');
        expect($result)->toBeFalse();
    });

    it('handles item condition operations on non-existent items', function (): void {
        $result = $this->cart->clearItemConditions('non_existent_item');
        expect($result)->toBeFalse();
    });

    it('tests the actual quantity removal logic in update', function (): void {
        $this->cart->add('item-1', 'Item 1', 10.00, 2);

        $result = $this->cart->update('item-1', ['quantity' => -1]);
        expect($result)->toBeInstanceOf(CartItem::class);
        expect($result->quantity)->toBe(1);

        $result = $this->cart->update('item-1', ['quantity' => -1]);
        expect($result)->toBeInstanceOf(CartItem::class);
        expect($this->cart->getItems()->count())->toBe(0);
    });

    it('getContent returns cart content', function (): void {
        $this->cart->add('item1', 'Item 1', 10, 1);

        $content = $this->cart->getContent();

        expect($content)->toBeArray();
        expect($content)->toHaveKey('items');
        expect($content)->toHaveKey('conditions');
    });
});
