<?php

declare(strict_types=1);

use AIArmada\Cart\Cart as BaseCart;
use AIArmada\Cart\Testing\InMemoryStorage;
use AIArmada\CommerceSupport\Targeting\Contracts\TargetingContextInterface;
use AIArmada\CommerceSupport\Targeting\Contracts\TargetingRuleEvaluator;
use AIArmada\CommerceSupport\Targeting\Exceptions\TargetingRuleEvaluationException;
use AIArmada\CommerceSupport\Targeting\TargetingContext;
use AIArmada\CommerceSupport\Targeting\TargetingEngine;
use Illuminate\Support\Collection;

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

    expect($engine->validate($targeting))->not->toBeEmpty()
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

it('preserves typed evaluator failures through nested expressions and direct entry points', function (): void {
    $engine = new TargetingEngine;
    $context = new TargetingContext(null);
    $engine->registerEvaluator(new class implements TargetingRuleEvaluator
    {
        public function supports(string $type): bool
        {
            return $type === $this->getType();
        }

        public function getType(): string
        {
            return 'unavailable_evidence';
        }

        public function validate(array $rule): array
        {
            return [];
        }

        public function evaluate(array $rule, TargetingContextInterface $context): bool
        {
            throw TargetingRuleEvaluationException::forRule($this->getType(), 'unavailable');
        }
    });
    $invalid = ['type' => 'unavailable_evidence'];
    $match = ['type' => 'cart_value', 'operator' => '=', 'value' => 0];
    $nonMatch = ['type' => 'cart_value', 'operator' => '>', 'value' => 0];

    expect($engine->evaluateExpression(['not' => ['or' => [$invalid, $nonMatch]]], $context))->toBeFalse()
        ->and($engine->evaluateExpression(['not' => ['and' => [$invalid, $match]]], $context))->toBeFalse()
        ->and($engine->evaluateExpression(['not' => ['not' => $invalid]], $context))->toBeFalse()
        ->and($engine->evaluateExpression(['or' => [$match, $invalid]], $context))->toBeFalse()
        ->and($engine->evaluateExpression(['or' => [$invalid, $match]], $context))->toBeFalse()
        ->and($engine->evaluateExpression(['not' => ['and' => [$nonMatch, $invalid]]], $context))->toBeFalse()
        ->and($engine->evaluateAny([$match, $invalid], $context))->toBeFalse()
        ->and($engine->evaluateAny([$invalid, $match], $context))->toBeFalse()
        ->and($engine->evaluateRule($invalid, $context))->toBeFalse();
});

it('rejects malformed time rules and ambiguous expression structures', function (): void {
    $engine = new TargetingEngine;
    $context = new TargetingContext(null);
    $rules = [
        ['type' => 'date_range', 'operator' => 'before', 'date' => '2026-01-01', 'timezone' => 'Not/AZone'],
        ['type' => 'date_range', 'operator' => 'before', 'date' => '2026-02-30'],
        ['type' => 'time_window', 'start' => ['invalid'], 'end' => '17:00'],
        ['type' => 'day_of_week', 'days' => ['not-a-day']],
        ['type' => 'cart_value', 'operator' => 'invalid', 'value' => 0],
    ];

    foreach ($rules as $rule) {
        expect($engine->evaluateExpression(['not' => $rule], $context))->toBeFalse();
    }

    expect($engine->evaluateExpression(['not' => ['and' => [], 'or' => []]], $context))->toBeFalse();
});

it('rejects explicit empty operators and malformed integer operands under negation', function (): void {
    $engine = new TargetingEngine;
    $context = new TargetingContext(null);

    foreach ([
        ['type' => 'cart_value', 'operator' => '', 'value' => 10000],
        ['type' => 'cart_quantity', 'operator' => null, 'value' => 1],
        ['type' => 'cart_value', 'operator' => 'between', 'min' => 200, 'max' => 100],
        ['type' => 'clv', 'value' => '9223372036854775808'],
        ['type' => 'cart_quantity', 'value' => '1.5'],
        ['type' => 'item_constraint', 'constraint' => 'invalid', 'value' => 1],
        ['type' => 'item_attribute', 'attribute' => 'sku', 'match' => 'invalid', 'value' => 'A'],
        ['type' => 'first_purchase', 'value' => 'false'],
        ['type' => 'coupon_usage_limit', 'operator' => 'invalid', 'max_uses' => 1],
        ['type' => 'product_in_cart', 'value' => [['invalid']]],
        ['type' => 'geographic', 'countries' => false],
    ] as $rule) {
        expect($engine->evaluateExpression(['not' => $rule], $context))->toBeFalse();
    }
});

it('compares integer item constraints exactly and fails closed on overflow', function (): void {
    $cart = new class
    {
        /** @return Collection<int, object> */
        public function getItems(): Collection
        {
            $item = new class
            {
                public int $quantity = 3;

                public int $price = 9007199254740993;

                public function getAttribute(string $key): ?string
                {
                    return null;
                }
            };
            $overflow = clone $item;
            $overflow->price = PHP_INT_MAX;

            return collect([$item, $overflow]);
        }
    };
    $engine = new TargetingEngine;
    $context = new TargetingContext($cart);
    $quantity = ['type' => 'item_constraint', 'constraint' => 'quantity', 'operator' => '=', 'value' => 3, 'match' => 'all'];

    expect($engine->evaluateRule($quantity, $context))->toBeTrue()
        ->and($engine->evaluateExpression(['not' => $quantity], $context))->toBeFalse()
        ->and($engine->evaluateRule(array_replace($quantity, ['operator' => '!=']), $context))->toBeFalse()
        ->and($engine->evaluateRule(['type' => 'item_constraint', 'constraint' => 'price', 'operator' => '>', 'value' => 9007199254740992, 'match' => 'all'], $context))->toBeTrue()
        ->and($engine->evaluateExpression(['not' => ['type' => 'item_constraint', 'constraint' => 'total', 'operator' => '>', 'value' => 0]], $context))->toBeFalse();
});

it('rejects absent and conflicting operands before negation while preserving explicit null comparisons', function (): void {
    $engine = new TargetingEngine;
    $context = new TargetingContext(null);

    foreach ([
        ['type' => 'metadata', 'key' => 'membership', 'operator' => '='],
        ['type' => 'user_attribute', 'attribute' => 'membership', 'operator' => '!='],
        ['type' => 'item_attribute', 'attribute' => 'sku'],
        ['type' => 'product_quantity', 'product' => ['A'], 'value' => 1],
        ['type' => 'product_quantity', 'product' => 'A', 'products' => ['B'], 'value' => 1],
        ['type' => 'product_quantity', 'products' => 'A', 'value' => 1],
        ['type' => 'channel', 'operator' => '=', 'value' => 1],
        ['type' => 'device', 'operator' => 'in', 'values' => [1]],
        ['type' => 'referrer', 'operator' => '!=', 'value' => 1],
        ['type' => 'metadata', 'key' => 'membership', 'operator' => 'in', 'values' => ['gold'], 'value' => 'silver'],
    ] as $rule) {
        expect($engine->validate(['mode' => 'custom', 'expression' => ['not' => $rule]]))->not->toBeEmpty()
            ->and($engine->evaluateExpression(['not' => $rule], $context))->toBeFalse();
    }

    expect($engine->validate(['rules' => [['type' => 'metadata', 'key' => 'membership', 'operator' => '=', 'value' => null]]]))->toBeEmpty();
});

it('rejects reversed ranges and ambiguous temporal operands before negation', function (): void {
    $engine = new TargetingEngine;
    $context = new TargetingContext(null);
    $nonMatch = ['type' => 'cart_value', 'operator' => '>', 'value' => 5000];

    foreach ([
        ['type' => 'date_range', 'operator' => 'between', 'start' => '2026-12-31', 'end' => '2026-01-01'],
        ['type' => 'date_range', 'operator' => 'between', 'start' => '2026-01-01', 'start_date' => '2026-02-01', 'end' => '2026-12-31'],
        ['type' => 'time_window', 'start' => "09:00\n", 'end' => '17:00'],
        ['type' => 'time_window', 'start' => '09:00', 'start_time' => '10:00', 'end' => '17:00'],
        ['type' => 'day_of_week', 'days' => ['mon'], 'values' => ['tue']],
        ['type' => 'day_of_week', 'days' => ['day' => 'mon']],
    ] as $invalid) {
        expect($engine->validate(['mode' => 'custom', 'expression' => $invalid]))->not->toBeEmpty()
            ->and($engine->evaluateExpression(['not' => ['and' => [$nonMatch, $invalid]]], $context))->toBeFalse()
            ->and($engine->evaluateExpression(['not' => ['and' => [$invalid, $nonMatch]]], $context))->toBeFalse();
    }
});

it('rejects contradictory numeric operands in every targeting mode without changing valid shapes', function (): void {
    $engine = new TargetingEngine;
    $context = new TargetingContext(null);
    $match = ['type' => 'cart_quantity', 'operator' => '>=', 'value' => 0];

    foreach ([
        ['type' => 'cart_value'],
        ['type' => 'cart_quantity'],
        ['type' => 'clv'],
        ['type' => 'product_quantity', 'product' => 'SKU-001'],
        ['type' => 'item_constraint', 'constraint' => 'quantity', 'match' => 'all'],
    ] as $base) {
        $between = [...$base, 'operator' => 'between', 'min' => 0, 'max' => 10];
        $comparison = [...$base, 'operator' => $base['type'] === 'product_quantity' ? 'gte' : '>=', 'value' => 0];

        $evaluator = $engine->getEvaluator($base['type']);

        expect($evaluator)->not->toBeNull()
            ->and($evaluator->validate($between))->toBeEmpty()
            ->and($evaluator->validate($comparison))->toBeEmpty()
            ->and($engine->validate(['rules' => [$between]]))->toBeEmpty()
            ->and($engine->validate(['rules' => [$comparison]]))->toBeEmpty();

        foreach ([
            [...$between, 'value' => 1],
            [...$between, 'value' => null],
            [...$comparison, 'min' => 0],
            [...$comparison, 'max' => null],
            [...$comparison, 'min' => 0, 'max' => 10],
            [...$base, 'value' => 0, 'max' => 10],
            [...$comparison, 'values' => [0]],
            [...$comparison, 'operator' => null],
        ] as $invalid) {
            expect($evaluator->validate($invalid))->not->toBeEmpty()
                ->and($evaluator->evaluate($invalid, $context))->toBeFalse()
                ->and($engine->validate(['rules' => [$invalid]]))->not->toBeEmpty()
                ->and($engine->evaluateRule($invalid, $context))->toBeFalse()
                ->and($engine->evaluateExpression(['not' => $invalid], $context))->toBeFalse();

            foreach ([[$match, $invalid], [$invalid, $match]] as $rules) {
                expect($engine->evaluateAll($rules, $context))->toBeFalse()
                    ->and($engine->evaluateAny($rules, $context))->toBeFalse()
                    ->and($engine->evaluateExpression(['not' => ['and' => $rules]], $context))->toBeFalse()
                    ->and($engine->evaluateExpression(['or' => $rules], $context))->toBeFalse();
            }
        }
    }
});
