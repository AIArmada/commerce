<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Targeting\TargetingContext;
use AIArmada\Orders\Models\Order;
use AIArmada\Promotions\Enums\PromotionType;
use AIArmada\Promotions\Models\Promotion;
use AIArmada\Promotions\Services\PromotionService;
use Carbon\CarbonImmutable;

it('normalizes promotion codes on write and resolves them exactly', function (): void {
    $promotion = Promotion::create([
        'name' => 'Normalized Code',
        'code' => '  save10  ',
        'discount_value' => 10,
        'is_active' => true,
    ]);

    $context = new TargetingContext(null);

    expect($promotion->code)->toBe('SAVE10')
        ->and(app(PromotionService::class)->findApplicableCodePromotion(' sAvE10 ', $context)?->getKey())
        ->toBe($promotion->getKey());
});

it('keeps the default promotion evaluation byte-identical to the additive as-of path', function (): void {
    $promotion = Promotion::factory()->automatic()->active()->create([
        'name' => 'Parity Promotion',
        'discount_value' => 10,
        'min_purchase_amount' => null,
        'min_quantity' => null,
        'per_customer_limit' => null,
    ]);
    $context = new TargetingContext(null);
    $service = app(PromotionService::class);

    $default = $service->getApplicablePromotions($context)->pluck('id')->all();
    $asOf = $service->getApplicablePromotionsAsOf($context, CarbonImmutable::now())->pluck('id')->all();

    expect($default)->toBe($asOf)->toContain($promotion->getKey());
});

it('evaluates promotions at the supplied instant', function (): void {
    $startsAt = CarbonImmutable::parse('2025-01-02 10:00:00');
    $endsAt = $startsAt->addHour();
    $promotion = Promotion::factory()->automatic()->active()->create([
        'name' => 'Historical Promotion',
        'discount_value' => 10,
        'min_purchase_amount' => null,
        'min_quantity' => null,
        'per_customer_limit' => null,
        'usage_limit' => null,
        'usage_count' => 0,
        'starts_at' => $startsAt,
        'ends_at' => $endsAt,
    ]);
    $context = new TargetingContext(null);
    $service = app(PromotionService::class);

    expect($service->getApplicablePromotionsAsOf($context, $startsAt->subSecond())->pluck('id')->all())
        ->not->toContain($promotion->getKey())
        ->and($service->getApplicablePromotionsAsOf($context, $startsAt)->pluck('id')->all())
        ->toContain($promotion->getKey())
        ->and($service->getApplicablePromotionsAsOf($context, $endsAt->addSecond())->pluck('id')->all())
        ->not->toContain($promotion->getKey());
});

it('uses the fakeable clock for default evaluation across a promotion boundary', function (): void {
    $startsAt = CarbonImmutable::parse('2025-01-02 10:00:00');
    $promotion = Promotion::factory()->automatic()->active()->create([
        'name' => 'Clock Boundary Promotion',
        'discount_value' => 10,
        'min_purchase_amount' => null,
        'min_quantity' => null,
        'per_customer_limit' => null,
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->addHour(),
    ]);
    $context = new TargetingContext(null);
    $service = app(PromotionService::class);

    try {
        CarbonImmutable::setTestNow($startsAt->subSecond());
        $before = $service->getApplicablePromotions($context)->pluck('id')->all();
        $beforeAsOf = $service->getApplicablePromotionsAsOf($context, CarbonImmutable::now())->pluck('id')->all();

        CarbonImmutable::setTestNow($startsAt->addSecond());
        $after = $service->getApplicablePromotions($context)->pluck('id')->all();
        $afterAsOf = $service->getApplicablePromotionsAsOf($context, CarbonImmutable::now())->pluck('id')->all();
    } finally {
        CarbonImmutable::setTestNow();
    }

    expect($before)->toBe($beforeAsOf)
        ->not->toContain($promotion->getKey())
        ->and($after)->toBe($afterAsOf)
        ->toContain($promotion->getKey());
});

it('enforces a per-customer limit from owner-scoped order allocations', function (): void {
    $owner = User::factory()->create();
    $customer = User::factory()->create();

    $promotion = OwnerContext::withOwner($owner, fn (): Promotion => Promotion::create([
        'name' => 'Customer Capped Promotion',
        'discount_value' => 10,
        'per_customer_limit' => 1,
        'is_active' => true,
    ]));

    $context = new TargetingContext(null, $customer);
    $service = app(PromotionService::class);

    expect(OwnerContext::withOwner($owner, fn () => $service->getApplicablePromotions($context)->pluck('id')->all()))
        ->toContain($promotion->getKey());

    OwnerContext::withOwner($owner, fn () => Order::factory()->paid()->create([
        'customer_id' => $customer->getKey(),
        'metadata' => [
            'discount_data' => [
                'allocations' => [[
                    'provider_key' => 'promotions',
                    'requested_amount' => 1000,
                    'meta' => ['promotion_id' => $promotion->getKey()],
                ]],
            ],
        ],
    ]));

    $matches = OwnerContext::withOwner($owner, fn () => $service->getApplicablePromotions($context));

    expect($matches)->toBeEmpty();
});

it('atomically rejects usage increments after the promotion limit', function (): void {
    $promotion = Promotion::create([
        'name' => 'Atomic Limit',
        'discount_value' => 10,
        'usage_limit' => 1,
        'usage_count' => 0,
        'is_active' => true,
    ]);

    expect($promotion->tryIncrementUsage())->toBeTrue()
        ->and($promotion->tryIncrementUsage())->toBeFalse()
        ->and($promotion->fresh()->usage_count)->toBe(1);
});

it('does not silently ignore a rejected increment through the legacy model method', function (): void {
    $promotion = Promotion::create([
        'name' => 'Rejected Increment',
        'discount_value' => 10,
        'usage_limit' => 1,
        'is_active' => true,
    ]);

    $promotion->incrementUsage();

    expect(fn () => $promotion->incrementUsage())
        ->toThrow(LogicException::class);
});

it('does not combine non-stackable promotions with stackable promotions', function (): void {
    $exclusive = Promotion::factory()->automatic()->active()->create([
        'name' => 'Exclusive 50',
        'type' => PromotionType::Percentage,
        'discount_value' => 50,
        'priority' => 20,
        'is_stackable' => false,
        'min_purchase_amount' => null,
        'min_quantity' => null,
        'per_customer_limit' => null,
    ]);
    $stackable = Promotion::factory()->automatic()->active()->create([
        'name' => 'Stackable 500',
        'type' => PromotionType::Fixed,
        'discount_value' => 500,
        'priority' => 10,
        'is_stackable' => true,
        'min_purchase_amount' => null,
        'min_quantity' => null,
        'per_customer_limit' => null,
    ]);

    $result = app(PromotionService::class)->calculateDiscounts(new TargetingContext(null), 10000);

    expect($result['discount'])->toBe(5000)
        ->and($result['applied'])->toHaveCount(1)
        ->and($result['applied']->first()->is($exclusive))->toBeTrue()
        ->and($result['applied']->contains($stackable))->toBeFalse();
});
