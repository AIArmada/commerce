<?php

declare(strict_types=1);

use AIArmada\Cart\Conditions\CartCondition;
use AIArmada\Cart\Conditions\ConditionPresets;
use AIArmada\Cart\Exceptions\InvalidCartConditionException;
use AIArmada\Cart\Facades\Cart;

describe('Shipping Conditions', function (): void {
    beforeEach(function (): void {
        Cart::clear();
    });

    it('can add shipping using addShipping method', function (): void {
        Cart::add('item', 'Item', 50.00, 1);

        Cart::addShipping('Standard Shipping', 10.00);

        expect(Cart::getConditions())->toHaveCount(1);
        expect(Cart::total()->getAmount())->toBe(6000);

        $shipping = Cart::getConditions()->first();
        expect($shipping->getName())->toBe('Standard Shipping');
        expect($shipping->getType())->toBe('shipping');
    });

    it('can remove shipping using removeShipping method', function (): void {
        Cart::add('item', 'Item', 50.00, 1);
        Cart::addShipping('Express Shipping', 20.00);

        Cart::removeShipping();

        expect(Cart::getConditionsByType('shipping'))->toHaveCount(0);
        expect(Cart::total()->getAmount())->toBe(5000);
    });

    it('replaces existing shipping when adding new shipping', function (): void {
        Cart::add('item', 'Item', 50.00, 1);
        Cart::addShipping('Standard', 10.00);
        Cart::addShipping('Express', 25.00);

        $shippingConditions = Cart::getConditionsByType('shipping');

        expect($shippingConditions)->toHaveCount(1);
        expect($shippingConditions->first()->getName())->toBe('Express');
        expect(Cart::total()->getAmount())->toBe(7500);
    });

    it('handles string shipping values', function (): void {
        Cart::add('item', 'Item', 100.00, 1);

        Cart::addShipping('Shipping', '15.00');

        expect(Cart::total()->getAmount())->toBe(11500);
    });

    it('handles integer cent shipping values', function (): void {
        Cart::add('item', 'Item', 100.00, 1);

        Cart::addShipping('Shipping', 2000);

        expect(Cart::total()->getAmount())->toBe(12000);
    });

    it('can add percentage-based shipping', function (): void {
        Cart::add('item', 'Item', 100.00, 1);

        Cart::addShipping('Calculated Shipping', '10%');

        expect(Cart::total()->getAmount())->toBe(11000);
    });
});

describe('Multiple Shipping Scenarios', function (): void {
    beforeEach(function (): void {
        Cart::clear();
    });

    it('applies shipping after item conditions', function (): void {
        Cart::add('item', 'Item', 100.00, 1);
        Cart::addDiscount('SAVE10', '-10%');
        Cart::addShipping('Shipping', 15.00);

        expect(Cart::total()->getAmount())->toBe(10500);
    });

    it('applies shipping after tax (shipping targets total)', function (): void {
        Cart::add('item', 'Item', 100.00, 1);
        Cart::addShipping('Shipping', 10.00);
        Cart::addTax('VAT', '10%');

        expect(Cart::total()->getAmount())->toBe(12000);
    });

    it('calculates free shipping correctly', function (): void {
        Cart::add('item', 'Item', 100.00, 1);

        Cart::addShipping('Free Shipping', 0.00);

        expect(Cart::total()->getAmount())->toBe(10000);
    });

    it('waives the current shipping charge through lazy and eager pipelines', function (bool $lazy): void {
        config()->set('cart.performance.lazy_pipeline', $lazy);

        Cart::add('item', 'Item', 100.00, 1);
        Cart::addCondition(ConditionPresets::freeShipping());

        expect(Cart::total()->getAmount())->toBe(10000);

        Cart::addShipping('Standard Shipping', 8.00);

        expect(Cart::total()->getAmount())->toBe(10000)
            ->and(Cart::subtotalWithoutConditions()->getAmount())->toBe(10000);

        Cart::addShipping('Express Shipping', 15.00);

        expect(Cart::total()->getAmount())->toBe(10000);

        Cart::addShipping('Economy Shipping', 5.00);

        expect(Cart::total()->getAmount())->toBe(10000);

        Cart::removeShipping();

        expect(Cart::total()->getAmount())->toBe(10000);
    })->with([
        'lazy pipeline' => [true],
        'eager pipeline' => [false],
    ]);

    it('waives percentage-based shipping without touching merchandise', function (): void {
        Cart::add('item', 'Item', 100.00, 1);
        Cart::addShipping('Calculated Shipping', '10%');
        Cart::addCondition(ConditionPresets::freeShipping());

        expect(Cart::total()->getAmount())->toBe(10000);
    });

    it('waives shipping only once when free shipping conditions stack', function (): void {
        Cart::add('item', 'Item', 100.00, 1);
        Cart::addShipping('Standard Shipping', 8.00);
        Cart::addCondition(ConditionPresets::freeShipping('First Free Shipping'));
        Cart::addCondition(ConditionPresets::freeShipping('Second Free Shipping'));

        expect(Cart::total()->getAmount())->toBe(10000);
    });

    it('rejects a free shipping condition outside the shipping phase', function (): void {
        expect(fn () => ConditionPresets::freeShipping()->with([
            'target_definition' => 'cart@cart_subtotal/free-shipping',
        ]))->toThrow(InvalidCartConditionException::class, 'Free shipping conditions must target the cart at the shipping phase');
    });
});

describe('Shipping Methods', function (): void {
    beforeEach(function (): void {
        Cart::clear();
    });

    it('supports different shipping methods', function (): void {
        $methods = [
            ['name' => 'Standard', 'cost' => 5.00, 'expected' => 5500],
            ['name' => 'Express', 'cost' => 15.00, 'expected' => 6500],
            ['name' => 'Overnight', 'cost' => 30.00, 'expected' => 8000],
        ];

        Cart::add('item', 'Item', 50.00, 1);

        foreach ($methods as $method) {
            Cart::clear();
            Cart::add('item', 'Item', 50.00, 1);
            Cart::addShipping($method['name'], $method['cost']);

            expect(Cart::total()->getAmount())->toBe($method['expected']);
        }
    });

    it('can query current shipping method', function (): void {
        Cart::add('item', 'Item', 50.00, 1);
        Cart::addShipping('Express Shipping', 25.00);

        $shipping = Cart::getConditionsByType('shipping')->first();

        expect($shipping)->not->toBeNull();
        expect($shipping->getName())->toBe('Express Shipping');
        expect($shipping->getCalculatedValue(5000))->toBe(2500);
    });
});

describe('Isolated shipping bucket', function (): void {
    beforeEach(function (): void {
        Cart::clear();
    });

    it('never discounts merchandise and applies shipping discounts after charges', function (bool $lazy, int | string $shipping, int | string $discount, bool $waive, int $expected): void {
        config()->set('cart.performance.lazy_pipeline', $lazy);

        Cart::add('item', 'Item', 10000, 1);
        Cart::addCondition(new CartCondition(
            name: 'Shipping voucher',
            type: 'voucher',
            target: 'cart@shipping/aggregate',
            value: $discount,
            order: 0,
        ));

        if ($shipping !== 0) {
            Cart::addCondition(new CartCondition('Shipping', 'shipping', 'cart@shipping/aggregate', $shipping, order: 80));
        }

        if ($waive) {
            Cart::addCondition(ConditionPresets::freeShipping());
        }

        expect(Cart::total()->getAmount())->toBe(10000 + $expected)
            ->and(Cart::getRawShippingTotal())->toBe($expected);
    })->with([true, false])->with([
        'percentage' => [1500, '-50%', false, 750],
        'fixed' => [1500, -500, false, 1000],
        'waived' => [1500, -500, true, 0],
        'exceeds shipping' => [1500, -2000, false, 0],
        'no shipping' => [0, -500, false, 0],
        'percentage shipping' => ['10%', '-50%', false, 500],
    ]);
});

it('exempts cart tax while preserving merchandise shipping and fees', function (bool $lazy): void {
    Cart::withLazyPipeline($lazy);
    Cart::add('item', 'Item', 10000, 1);
    Cart::addCondition(ConditionPresets::taxExempt());
    expect(Cart::total()->getAmount())->toBe(10000);

    Cart::addShipping('Shipping', 500);
    Cart::addCondition(ConditionPresets::serviceFee(100));
    Cart::addCondition(ConditionPresets::taxRate(6));
    expect(Cart::total()->getAmount())->toBe(10600);

    Cart::removeCondition('Tax Exempt');
    expect(Cart::total()->getAmount())->toBeGreaterThan(10600);
})->with([true, false]);
