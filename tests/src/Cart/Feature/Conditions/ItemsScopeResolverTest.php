<?php

declare(strict_types=1);

use AIArmada\Cart\Conditions\CartCondition;
use AIArmada\Cart\Conditions\ConditionPresets;
use AIArmada\Cart\Conditions\Target;
use AIArmada\Cart\Facades\Cart;

describe('Item scope execution', function (): void {
    beforeEach(function (): void {
        Cart::clear();
    });

    it('applies line and unit discounts separately', function (bool $lazy): void {
        config()->set('cart.performance.lazy_pipeline', $lazy);
        Cart::add('a', 'A', 1000, 2);
        Cart::add('b', 'B', 3000, 1);
        Cart::addCondition(ConditionPresets::itemFixedDiscount(100));

        expect(Cart::getRawSubtotal())->toBe(4800);

        Cart::addCondition(new CartCondition('Unit discount', 'discount', 'items@item_discount/per-unit', -50, order: 20));

        expect(Cart::getRawSubtotal())->toBe(4650);
    })->with([true, false]);

    it('applies caps per unit and preserves integer remainders', function (bool $lazy): void {
        config()->set('cart.performance.lazy_pipeline', $lazy);
        Cart::add('a', 'A', 1000, 3);
        Cart::addCondition(new CartCondition('Unit discount', 'discount', 'items@item_discount/per-unit', '-10%', maxDiscount: 80));

        expect(Cart::getRawSubtotal())->toBe(2760);
    })->with([true, false]);

    it('groups matching lines and limits groups deterministically', function (bool $lazy): void {
        config()->set('cart.performance.lazy_pipeline', $lazy);
        Cart::add('a', 'A', 1000, 2, ['category' => 'electronics']);
        Cart::add('b', 'B', 2000, 1, ['category' => 'electronics']);
        Cart::add('c', 'C', 3000, 1, ['category' => 'clothing']);
        Cart::addCondition(new CartCondition('Group discount', 'discount', Target::items()->applyPerGroup()->groupBy('attributes.category')->build(), -500));

        expect(Cart::getRawSubtotal())->toBe(6000);

        Cart::removeCondition('Group discount');
        Cart::addCondition(new CartCondition('Limited group discount', 'discount', Target::items()->applyPerGroup()->groupBy('attributes.category', limit: 1)->build(), -500));

        expect(Cart::getRawSubtotal())->toBe(6500);
    })->with([true, false]);

    it('aggregates only matching items and does not over-discount them', function (bool $lazy): void {
        config()->set('cart.performance.lazy_pipeline', $lazy);
        Cart::add('a', 'A', 1000, 2, ['category' => 'electronics']);
        Cart::add('b', 'B', 3000, 1, ['category' => 'clothing']);
        $target = Target::items()->whereAttribute('category', '=', 'electronics')->applyAggregate()->build();
        Cart::addCondition(new CartCondition('First discount', 'discount', $target, -1500));
        Cart::addCondition(new CartCondition('Second discount', 'discount', $target, -1500, order: 20));

        expect(Cart::getRawSubtotal())->toBe(3000);
    })->with([true, false]);

    it('applies a directly attached line discount once', function (bool $lazy): void {
        config()->set('cart.performance.lazy_pipeline', $lazy);
        Cart::add('a', 'A', 1000, 3);
        Cart::addItemCondition('a', ConditionPresets::itemFixedDiscount(100));

        expect(Cart::getRawSubtotal())->toBe(2900);
    })->with([true, false]);

    it('does not double apply an attached dynamic item condition', function (bool $lazy): void {
        config()->set('cart.performance.lazy_pipeline', $lazy);
        Cart::add('a', 'A', 1000, 3);
        Cart::add('b', 'B', 1000, 1);
        Cart::registerDynamicCondition(new CartCondition(
            name: 'Dynamic line discount',
            type: 'discount',
            target: 'items@item_discount/per-item',
            value: -100,
            rules: [static fn ($cart, $item): bool => $item !== null && $item->quantity >= 3],
        ));

        expect(Cart::getRawSubtotal())->toBe(3900)
            ->and(Cart::getRawTotal())->toBe(3900);
    })->with([true, false]);
});
