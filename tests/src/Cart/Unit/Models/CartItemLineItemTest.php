<?php

declare(strict_types=1);

use AIArmada\Cart\Conditions\CartCondition;
use AIArmada\Cart\Models\CartItem;
use AIArmada\CommerceSupport\Contracts\Payment\LineItemInterface;
use Akaunting\Money\Money;

describe('CartItem LineItemInterface implementation', function (): void {
    it('exposes identity, quantity and exact money through the line item contract', function (): void {
        $item = new CartItem(
            id: 'product-123',
            name: 'Awesome Widget',
            price: 5000,
            quantity: 3,
        );

        expect($item)->toBeInstanceOf(LineItemInterface::class)
            ->and($item->getLineItemId())->toBe('product-123')
            ->and($item->getLineItemName())->toBe('Awesome Widget')
            ->and($item->getLineItemQuantity())->toBe(3)
            ->and($item->getLineItemPrice())->toBeInstanceOf(Money::class)
            ->and($item->getLineItemPrice()->getAmount())->toBe(5000)
            ->and($item->getLineItemSubtotal())->toBeInstanceOf(Money::class)
            ->and($item->getLineItemSubtotal()->getAmount())->toBe(15000)
            ->and($item->getLineItemTotal())->toBeInstanceOf(Money::class)
            ->and($item->getLineItemTotal()->getAmount())->toBe(15000)
            ->and($item->getLineItemDiscount())->toBeInstanceOf(Money::class)
            ->and($item->getLineItemDiscount()->getAmount())->toBe(0)
            ->and($item->getLineItemTaxPercent())->toBe(0.0)
            ->and($item->getLineItemCategory())->toBeNull()
            ->and($item->getLineItemSku())->toBe('product-123');
    });

    it('returns line item discount as Money', function (): void {
        $discount = new CartCondition(
            name: 'item-discount',
            type: 'discount',
            target: 'items@item_discount/per-item',
            value: '-10%',
        );

        $item = new CartItem(
            id: 'product-1',
            name: 'Test Product',
            price: 10000,
            quantity: 1,
            conditions: [$discount],
        );

        $discountAmount = $item->getLineItemDiscount();

        expect($discountAmount)->toBeInstanceOf(Money::class)
            ->and($discountAmount->getAmount())->toEqual(1000);
    });

    it('returns line item tax percent from condition', function (): void {
        $tax = new CartCondition(
            name: 'sst',
            type: 'tax',
            target: 'items@item_discount/per-item',
            value: '+6%',
        );

        $item = new CartItem(
            id: 'product-1',
            name: 'Test Product',
            price: 10000,
            quantity: 1,
            conditions: [$tax],
        );

        expect($item->getLineItemTaxPercent())->toBe(6.0);
    });

    it('returns line item tax percent from attribute', function (): void {
        $item = new CartItem(
            id: 'product-1',
            name: 'Test Product',
            price: 10000,
            quantity: 1,
            attributes: ['tax_percent' => 8.0],
        );

        expect($item->getLineItemTaxPercent())->toBe(8.0);
    });

    it('returns line item subtotal with the specified discount application', function (string $application, int $expected): void {
        $discount = new CartCondition(
            name: 'item-discount',
            type: 'discount',
            target: 'items@item_discount/' . $application,
            value: '-1000',
        );

        $item = new CartItem(
            id: 'product-1',
            name: 'Test Product',
            price: 5000,
            quantity: 2,
            conditions: [$discount],
        );

        $subtotal = $item->getLineItemSubtotal();

        expect($subtotal->getAmount())->toEqual($expected);
    })->with([
        'per line' => ['per-item', 9000],
        'per unit' => ['per-unit', 8000],
    ]);

    it('returns line item category from attributes', function (): void {
        $item = new CartItem(
            id: 'product-1',
            name: 'Test Product',
            price: 5000,
            quantity: 1,
            attributes: ['category' => 'electronics'],
        );

        expect($item->getLineItemCategory())->toBe('electronics');
    });

    it('returns line item metadata', function (): void {
        $item = new CartItem(
            id: 'product-123',
            name: 'Test Product',
            price: 5000,
            quantity: 1,
            attributes: ['color' => 'red', 'size' => 'large'],
        );

        $metadata = $item->getLineItemMetadata();

        expect($metadata)->toBeArray()
            ->and($metadata['cart_item_id'])->toBe('product-123')
            ->and($metadata['attributes'])->toBe(['color' => 'red', 'size' => 'large']);
    });

    it('returns line item sku from attributes', function (): void {
        $item = new CartItem(
            id: 'product-1',
            name: 'Test Product',
            price: 5000,
            quantity: 1,
            attributes: ['sku' => 'SKU-12345'],
        );

        expect($item->getLineItemSku())->toBe('SKU-12345');
    });

    it('returns line item description from attributes', function (): void {
        $item = new CartItem(
            id: 'product-1',
            name: 'Test Product',
            price: 5000,
            quantity: 1,
            attributes: ['description' => 'A wonderful product'],
        );

        expect($item->getLineItemDescription())->toBe('A wonderful product');
    });

    it('returns line item image url from attributes', function (): void {
        $item = new CartItem(
            id: 'product-1',
            name: 'Test Product',
            price: 5000,
            quantity: 1,
            attributes: ['image_url' => 'https://example.com/image.jpg'],
        );

        expect($item->getLineItemImageUrl())->toBe('https://example.com/image.jpg');
    });
});
