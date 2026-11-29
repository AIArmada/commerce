<?php

declare(strict_types=1);

use AIArmada\Cart\Conditions\CartCondition;
use AIArmada\Cart\Conditions\ConditionPresets;
use AIArmada\Cart\Conditions\Enums\ConditionPhase;
use AIArmada\Cart\Conditions\Target;
use AIArmada\Cart\Facades\Cart;
use AIArmada\Cart\Runtime\Conditions\Pipeline\ConditionPipelineContext;
use AIArmada\Cart\Runtime\Conditions\Pipeline\LazyConditionPipeline;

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

it('carries item balances across phases and lazy partial reads', function (bool $lazy): void {
    config()->set('cart.performance.lazy_pipeline', $lazy);
    Cart::clear();
    Cart::add('a', 'A', 10000, 1);
    Cart::addCondition(new CartCondition('first', 'discount', 'items@pre_item/per-item', '-10%'));
    Cart::addCondition(new CartCondition('second', 'discount', 'items@item_discount/per-item', '-10%'));

    expect(Cart::getRawSubtotal())->toBe(8100)
        ->and(Cart::getRawTotal())->toBe(8100);
    $cart = Cart::getCurrentCart();
    $result = $cart->evaluateConditionPipeline();
    expect($result->itemTotals())->toBe(['a' => 8100])
        ->and($result->conditionDelta('first'))->toBe(-1000)
        ->and($result->conditionDelta('second'))->toBe(-900)
        ->and($result->discountTotal())->toBe(1900);

    $pipeline = new LazyConditionPipeline(
        ConditionPipelineContext::fromCart($cart),
    );
    expect($pipeline->getAmountAfterPhase(ConditionPhase::PRE_ITEM))->toBe(9000)
        ->and($pipeline->getAmountAfterPhase(ConditionPhase::ITEM_DISCOUNT))->toBe(8100)
        ->and($pipeline->getFullResult()->conditionDelta('second'))->toBe(-900);
    $pipeline->invalidate();
    expect($pipeline->getFullResult()->itemTotals())->toBe(['a' => 8100]);
})->with([true, false]);

it('applies dynamic aggregate and group discounts only to rule-eligible lines and removes them', function (bool $lazy): void {
    config()->set('cart.performance.lazy_pipeline', $lazy);
    Cart::clear();
    Cart::add('a', 'A', 2000, 1, ['category' => 'books']);
    Cart::add('b', 'B', 2000, 1, ['category' => 'books']);
    Cart::add('c', 'C', 2000, 1, ['category' => 'electronics']);
    Cart::add('d', 'D', 2000, 1, ['category' => 'excluded']);
    $rules = [static fn ($cart, $item): bool => $item !== null && $item->id !== 'd'];
    Cart::registerDynamicCondition(new CartCondition('aggregate', 'discount', 'items@item_discount/aggregate', -1000, rules: $rules));

    expect(Cart::getRawTotal())->toBe(7000);
    Cart::removeDynamicCondition('aggregate');
    expect(Cart::getRawTotal())->toBe(8000);

    Cart::registerDynamicCondition(new CartCondition('group', 'discount', Target::items()->applyPerGroup()->groupBy('category')->build(), -1000, rules: $rules));
    expect(Cart::getRawTotal())->toBe(6000);
    Cart::removeDynamicCondition('group');
    expect(Cart::getRawTotal())->toBe(8000);
})->with([true, false]);

it('keeps non-cart shipping phase adjustments outside the shipping bucket', function (bool $lazy): void {
    config()->set('cart.performance.lazy_pipeline', $lazy);
    Cart::clear();
    Cart::add('a', 'A', 10000, 1);
    Cart::addCondition(new CartCondition('freight', 'shipping', 'cart@shipping/aggregate', '+1000'));
    Cart::addCondition(new CartCondition('item adjustment', 'discount', 'items@shipping/per-item', '-100'));
    Cart::addCondition(new CartCondition('custom adjustment', 'discount', 'custom@shipping/aggregate', '-50'));

    expect(Cart::getRawTotal())->toBe(10850)
        ->and(Cart::getRawShippingTotal())->toBe(1000);
})->with([true, false]);

it('evaluates explicitly supplied items without reading newer live cart items', function (): void {
    Cart::clear();
    Cart::add('a', 'A', 1000, 1);
    $cart = Cart::getCurrentCart();
    $items = $cart->getItems();
    Cart::addCondition(new CartCondition('discount', 'discount', 'items@item_discount/per-item', -100));
    $conditions = $cart->getConditions();
    Cart::add('b', 'B', 2000, 1);

    $result = $cart->evaluateConditionPipeline(conditions: $conditions, items: $items);

    expect($result->initialAmount)->toBe(1000)
        ->and($result->itemTotals())->toBe(['a' => 900])
        ->and($result->total())->toBe(900);
});
