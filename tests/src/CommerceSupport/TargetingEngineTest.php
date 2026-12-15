<?php

declare(strict_types=1);

use AIArmada\Cart\Cart as BaseCart;
use AIArmada\Cart\Testing\InMemoryStorage;
use AIArmada\CommerceSupport\Targeting\TargetingContext;
use AIArmada\CommerceSupport\Targeting\TargetingEngine;

it('allows empty targeting as an explicit no restrictions configuration', function (): void {
    $engine = new TargetingEngine;

    expect($engine->evaluate([], new TargetingContext(null)))->toBeTrue();
});

it('fails closed for unknown targeting rule types', function (): void {
    $engine = new TargetingEngine;

    $targeting = [
        'mode' => 'all',
        'rules' => [
            ['type' => 'does_not_exist', 'value' => true],
        ],
    ];

    expect($engine->validate($targeting))->not->toBeEmpty()
        ->and($engine->evaluate($targeting, new TargetingContext(null)))->toBeFalse();
});

it('fails closed for malformed targeting rules', function (): void {
    $engine = new TargetingEngine;

    $targeting = [
        'mode' => 'all',
        'rules' => [
            ['operator' => '>=', 'value' => 5000],
        ],
    ];

    expect($engine->validate($targeting))->toContain('Rule 0: Rule type is required')
        ->and($engine->evaluate($targeting, new TargetingContext(null)))->toBeFalse();
});

it('fails closed for invalid custom targeting expressions', function (): void {
    $engine = new TargetingEngine;

    $targeting = [
        'mode' => 'custom',
        'expression' => [],
    ];

    expect($engine->validate($targeting))->not->toBeEmpty()
        ->and($engine->evaluate($targeting, new TargetingContext(null)))->toBeFalse()
        ->and($engine->evaluateExpression([], new TargetingContext(null)))->toBeFalse();
});

it('evaluates valid targeting rules', function (): void {
    $engine = new TargetingEngine;
    $cart = new class
    {
        public function getSubtotal(): int
        {
            return 5000;
        }

        public function getTotalQuantity(): int
        {
            return 3;
        }
    };

    $targeting = [
        'mode' => 'all',
        'rules' => [
            ['type' => 'cart_value', 'operator' => '>=', 'value' => 5000],
            ['type' => 'cart_quantity', 'operator' => '=', 'value' => 3],
        ],
    ];

    expect($engine->validate($targeting))->toBeEmpty()
        ->and($engine->evaluate($targeting, new TargetingContext($cart)))->toBeTrue();
});

it('extracts metadata from carts that expose an all metadata API', function (): void {
    $cart = new BaseCart(new InMemoryStorage, 'targeting-cart-context', events: null, eventsEnabled: false);
    $cart->add(
        id: 'ua-awakening-seat',
        name: 'AI Awakening seat',
        price: 9700,
        quantity: 2,
        attributes: [
            'sku' => 'ua-awakening-seat',
            'category' => 'event',
        ],
    );
    $cart->setMetadata('coupon_code', 'SAVE10');

    $context = TargetingContext::fromCart($cart);

    expect($context->cartContext->value)->toBe(19400)
        ->and($context->cartContext->quantity)->toBe(2)
        ->and($context->cartContext->productIdentifiers)->toBe(['ua-awakening-seat'])
        ->and($context->cartContext->productCategories)->toBe(['event'])
        ->and($context->cartContext->metadata)->toBe(['coupon_code' => 'SAVE10']);
});

it('validates evaluator-backed targeting rule types not listed in the legacy enum', function (): void {
    $engine = new TargetingEngine;

    $targeting = [
        'mode' => 'all',
        'rules' => [
            ['type' => 'payment_method', 'methods' => ['card']],
            ['type' => 'coupon_usage_limit', 'code' => 'WELCOME', 'max_uses' => 1],
            ['type' => 'referral_source', 'utm_source' => 'newsletter'],
        ],
    ];

    expect($engine->validate($targeting))->toBeEmpty();
});

it('fails closed and does not throw for malformed date_range rules', function (): void {
    $engine = new TargetingEngine;

    $targeting = [
        'mode' => 'all',
        'rules' => [
            [
                'type' => 'date_range',
                'operator' => 'between',
                'start' => 'not-a-date',
                'end' => 'also-not-a-date',
            ],
        ],
    ];

    expect($engine->validate($targeting))->toBeEmpty()
        ->and($engine->evaluate($targeting, new TargetingContext(null)))->toBeFalse();
});

it('fails validation when non-custom mode omits rules', function (): void {
    $engine = new TargetingEngine;

    $targeting = [
        'mode' => 'all',
    ];

    expect($engine->validate($targeting))->toContain('Non-custom targeting requires a non-empty rules array')
        ->and($engine->evaluate($targeting, new TargetingContext(null)))->toBeFalse();
});

it('fails validation when non-custom mode provides empty rules', function (): void {
    $engine = new TargetingEngine;

    $targeting = [
        'mode' => 'any',
        'rules' => [],
    ];

    expect($engine->validate($targeting))->toContain('Non-custom targeting requires at least one rule')
        ->and($engine->evaluate($targeting, new TargetingContext(null)))->toBeFalse();
});

it('does not negate invalid rule evaluations into eligibility', function (): void {
    $engine = new TargetingEngine;
    $context = new TargetingContext(null);
    $invalid = ['type' => 'date_range', 'operator' => 'between', 'start' => 'not-a-date', 'end' => 'also-not-a-date'];
    $valid = ['type' => 'cart_value', 'operator' => '>=', 'value' => 5000];

    expect($engine->evaluate(['mode' => 'custom', 'expression' => ['not' => $invalid]], $context))->toBeFalse()
        ->and($engine->evaluateExpression(['not' => ['and' => [$invalid, $valid]]], $context))->toBeFalse()
        ->and($engine->evaluateExpression(['not' => ['type' => 'unknown']], $context))->toBeFalse()
        ->and($engine->evaluateExpression(['not' => $valid], $context))->toBeTrue();
});
