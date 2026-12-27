<?php

declare(strict_types=1);

use AIArmada\Cart\Cart;
use AIArmada\Cart\Conditions\CartCondition;
use AIArmada\Cart\Conditions\ConditionTarget;
use AIArmada\Cart\Testing\ExampleRulesFactory;
use AIArmada\Cart\Testing\InMemoryStorage;

beforeEach(function (): void {
    $this->storage = new InMemoryStorage;
    $this->cart = new Cart($this->storage, 'test-identifier');
    $this->rulesFactory = new ExampleRulesFactory;
});

it('can set and get rules factory', function (): void {
    expect($this->cart->getRulesFactory())->toBeNull();

    $this->cart->setRulesFactory($this->rulesFactory);

    expect($this->cart->getRulesFactory())->toBe($this->rulesFactory);
});

it('can register dynamic condition with persistence', function (): void {
    $this->cart->setRulesFactory($this->rulesFactory);

    $condition = new CartCondition(
        name: 'test_discount',
        type: 'discount',
        target: 'cart@cart_subtotal/aggregate',
        value: '-10%',
        rules: [fn ($cart) => $cart->subtotalWithoutConditions()->getAmount() >= 100]
    );

    $this->cart->registerDynamicCondition($condition, null, 'min_order_discount');

    expect($this->cart->getDynamicConditions())->toHaveCount(1);
    expect($this->cart->getDynamicConditions()->has('test_discount'))->toBeTrue();

    $metadata = $this->cart->getDynamicConditionMetadata();
    expect($metadata)->toHaveKey('test_discount');
    expect($metadata['test_discount']['rule_factory_key'])->toBe('min_order_discount');
    expect($metadata['test_discount']['type'])->toBe('discount');
    expect($metadata['test_discount']['target_definition']['phase'])->toBe('cart_subtotal');
    expect($metadata['test_discount']['value'])->toBe('-10%');
});

it('can register dynamic condition without persistence', function (): void {
    $condition = new CartCondition(
        name: 'temp_discount',
        type: 'discount',
        target: 'cart@cart_subtotal/aggregate',
        value: '-5%',
        rules: [fn ($cart) => true]
    );

    $this->cart->registerDynamicCondition($condition);

    expect($this->cart->getDynamicConditions())->toHaveCount(1);

    $metadata = $this->cart->getDynamicConditionMetadata();
    expect($metadata)->toBeEmpty();
});

it('can restore dynamic conditions from metadata', function (): void {
    $this->cart->setRulesFactory($this->rulesFactory);

    $condition = new CartCondition(
        name: 'persistent_discount',
        type: 'discount',
        target: 'cart@cart_subtotal/aggregate',
        value: '-15%',
        rules: [fn ($cart) => $cart->subtotalWithoutConditions()->getAmount() >= 100]
    );

    $this->cart->registerDynamicCondition($condition, null, 'min_order_discount');

    $newCart = new Cart($this->storage, 'test-identifier');
    $newCart->setRulesFactory($this->rulesFactory);

    expect($newCart->getDynamicConditions())->toHaveCount(0);

    $newCart->restoreDynamicConditions();

    expect($newCart->getDynamicConditions())->toHaveCount(1);
    expect($newCart->getDynamicConditions()->has('persistent_discount'))->toBeTrue();

    $restoredCondition = $newCart->getDynamicConditions()->get('persistent_discount');
    expect($restoredCondition->getType())->toBe('discount');
    expect($restoredCondition->getTargetDefinition()->toDsl())->toBe('cart@cart_subtotal/aggregate');
    expect($restoredCondition->getValue())->toBe('-15%');
    expect($restoredCondition->isDynamic())->toBeTrue();
});

it('withRulesFactory automatically restores conditions', function (): void {
    $cart1 = new Cart($this->storage, 'test-identifier');
    $cart1->setRulesFactory($this->rulesFactory);

    $condition = new CartCondition(
        name: 'auto_restore_discount',
        type: 'discount',
        target: 'cart@cart_subtotal/aggregate',
        value: '-20%',
        rules: [fn ($cart) => true]
    );

    $cart1->registerDynamicCondition($condition, null, 'min_order_discount');

    $cart2 = new Cart($this->storage, 'test-identifier');
    $cart2->withRulesFactory($this->rulesFactory);

    expect($cart2->getDynamicConditions())->toHaveCount(1);
    expect($cart2->getDynamicConditions()->has('auto_restore_discount'))->toBeTrue();
});

it('can remove dynamic condition and its metadata', function (): void {
    $this->cart->setRulesFactory($this->rulesFactory);

    $condition = new CartCondition(
        name: 'removable_discount',
        type: 'discount',
        target: 'cart@cart_subtotal/aggregate',
        value: '-10%',
        rules: [fn ($cart) => true]
    );

    $this->cart->registerDynamicCondition($condition, null, 'min_order_discount');

    expect($this->cart->getDynamicConditions())->toHaveCount(1);
    expect($this->cart->getDynamicConditionMetadata())->toHaveKey('removable_discount');

    $this->cart->removeDynamicCondition('removable_discount');

    expect($this->cart->getDynamicConditions())->toHaveCount(0);
    expect($this->cart->getDynamicConditionMetadata())->not->toHaveKey('removable_discount');
});

it('can clear all dynamic conditions and metadata', function (): void {
    $this->cart->setRulesFactory($this->rulesFactory);

    for ($i = 1; $i <= 3; $i++) {
        $condition = new CartCondition(
            name: "discount_{$i}",
            type: 'discount',
            target: 'cart@cart_subtotal/aggregate',
            value: "-{$i}0%",
            rules: [fn ($cart) => true]
        );

        $this->cart->registerDynamicCondition($condition, null, 'min_order_discount');
    }

    expect($this->cart->getDynamicConditions())->toHaveCount(3);
    expect($this->cart->getDynamicConditionMetadata())->toHaveCount(3);

    $this->cart->clearDynamicConditions();

    expect($this->cart->getDynamicConditions())->toHaveCount(0);
    expect($this->cart->getDynamicConditionMetadata())->toHaveCount(0);
});

it('skips conditions without rule factory during restoration', function (): void {
    $this->cart->setRulesFactory($this->rulesFactory);

    $this->storage->putMetadata(
        'test-identifier',
        'default',
        'dynamic_conditions',
        [
            'invalid_condition' => [
                'type' => 'discount',
                'target' => 'cart@cart_subtotal/aggregate',
                'target_definition' => ConditionTarget::from('cart@cart_subtotal/aggregate')->toArray(),
                'value' => '-10%',
                'rule_factory_key' => 'non_existent_key',
                'created_at' => time(),
            ],
        ]
    );

    $newCart = new Cart($this->storage, 'test-identifier');
    $newCart->withRulesFactory($this->rulesFactory);

    expect($newCart->getDynamicConditions())->toHaveCount(0);
});

it('skips restoration when no rules factory is set', function (): void {
    $this->storage->putMetadata(
        'test-identifier',
        'default',
        'dynamic_conditions',
        [
            'some_condition' => [
                'type' => 'discount',
                'target' => 'cart@cart_subtotal/aggregate',
                'target_definition' => ConditionTarget::from('cart@cart_subtotal/aggregate')->toArray(),
                'value' => '-10%',
                'rule_factory_key' => 'min_order_discount',
                'created_at' => time(),
            ],
        ]
    );

    $cart = new Cart($this->storage, 'test-identifier');
    $cart->restoreDynamicConditions();

    expect($cart->getDynamicConditions())->toHaveCount(0);
});

it('handles metadata with missing rule factory key gracefully', function (): void {
    $this->cart->setRulesFactory($this->rulesFactory);

    $this->storage->putMetadata(
        'test-identifier',
        'default',
        'dynamic_conditions',
        [
            'no_factory_key' => [
                'type' => 'discount',
                'target' => 'cart@cart_subtotal/aggregate',
                'target_definition' => ConditionTarget::from('cart@cart_subtotal/aggregate')->toArray(),
                'value' => '-10%',
                'created_at' => time(),
            ],
        ]
    );

    $newCart = new Cart($this->storage, 'test-identifier');
    $newCart->withRulesFactory($this->rulesFactory);

    expect($newCart->getDynamicConditions())->toHaveCount(0);
});

it('restores conditions with custom metadata values', function (): void {
    $this->cart->setRulesFactory($this->rulesFactory);

    $condition = new CartCondition(
        name: 'custom_discount',
        type: 'discount',
        target: 'cart@cart_subtotal/aggregate',
        value: '-25%',
        attributes: ['description' => 'Special holiday discount', 'category' => 'seasonal'],
        order: 100,
        rules: [fn ($cart) => $cart->subtotalWithoutConditions()->getAmount() >= 50]
    );

    $this->cart->registerDynamicCondition($condition, null, 'min_order_discount');

    $newCart = new Cart($this->storage, 'test-identifier');
    $newCart->withRulesFactory($this->rulesFactory);

    $restoredCondition = $newCart->getDynamicConditions()->get('custom_discount');

    expect($restoredCondition->getAttributes())->toBe([
        'description' => 'Special holiday discount',
        'category' => 'seasonal',
    ]);
    expect($restoredCondition->getOrder())->toBe(100);
    expect($restoredCondition->getValue())->toBe('-25%');
});

it('persists and restores the maximum discount', function (): void {
    $this->cart->setRulesFactory($this->rulesFactory);

    $condition = new CartCondition(
        name: 'capped_discount',
        type: 'discount',
        target: 'cart@cart_subtotal/aggregate',
        value: '-50%',
        order: 100,
        rules: [fn ($cart) => true],
        maxDiscount: 1500,
    );

    $this->cart->registerDynamicCondition($condition, null, 'min_order_discount');

    expect($this->cart->getDynamicConditionMetadata()['capped_discount']['max_discount'])->toBe(1500);

    $newCart = new Cart($this->storage, 'test-identifier');
    $newCart->withRulesFactory($this->rulesFactory);

    $restored = $newCart->getDynamicConditions()->get('capped_discount');

    expect($restored)->not->toBeNull()
        ->and($restored->getValue())->toBe('-50%')
        ->and($restored->getMaxDiscount())->toBe(1500);
});

it('throws exception when registering non-dynamic condition with factory key', function (): void {
    $this->cart->setRulesFactory($this->rulesFactory);

    $staticCondition = new CartCondition(
        name: 'static_discount',
        type: 'discount',
        target: 'cart@cart_subtotal/aggregate',
        value: '-10%'
    );

    expect(fn () => $this->cart->registerDynamicCondition($staticCondition, null, 'min_order_discount'))
        ->toThrow(InvalidArgumentException::class, 'Only dynamic conditions (with rules) can be registered.');
});

it('recalculates cached discounts after each metadata mutation', function (): void {
    $cart = $this->cart->withLazyPipeline();
    $cart->add('a', 'A', 1000, 1);
    $cart->registerDynamicCondition(new CartCondition('vip', 'discount', 'cart@cart_subtotal/aggregate', '-10%', rules: [fn (Cart $cart) => $cart->hasMetadata('vip')]));

    expect((int) $cart->total()->getAmount())->toBe(1000);
    $cart->setMetadata('vip', true);
    expect((int) $cart->total()->getAmount())->toBe(900);
    $cart->removeMetadata('vip');
    expect((int) $cart->total()->getAmount())->toBe(1000);
    $cart->setMetadataBatch(['vip' => true]);
    expect((int) $cart->total()->getAmount())->toBe(900);
    $cart->clearMetadata();
    expect((int) $cart->total()->getAmount())->toBe(1000);
});

it('updates dependent discounts when a condition changes', function (): void {
    $cart = $this->cart->withLazyPipeline();
    $cart->add('a', 'A', 1000, 1);
    $cart->registerDynamicCondition(new CartCondition('vip', 'discount', 'cart@cart_subtotal/aggregate', '-10%', rules: [fn (Cart $cart) => $cart->getConditions()->has('trigger')]));

    expect($cart->getConditions()->has('vip'))->toBeFalse();
    $cart->addCondition(new CartCondition('trigger', 'discount', 'cart@cart_subtotal/aggregate', '-1'));
    expect($cart->getConditions()->has('vip'))->toBeTrue();
    $cart->removeCondition('trigger');
    expect($cart->getConditions()->has('vip'))->toBeFalse();
});

it('clears applied discounts from cached totals and storage', function (string $target): void {
    $cart = $this->cart->withLazyPipeline();
    $cart->add('a', 'A', 1000, 1);
    $cart->registerDynamicCondition(new CartCondition('vip', 'discount', $target, '-10%', rules: [fn () => true]));

    expect((int) $cart->total()->getAmount())->toBe(900);
    $cart->clearDynamicConditions();
    expect((int) $cart->total()->getAmount())->toBe(1000)
        ->and((int) (new Cart($this->storage, 'test-identifier'))->total()->getAmount())->toBe(1000);
})->with(['cart@cart_subtotal/aggregate', 'items@item_discount/per-item']);
