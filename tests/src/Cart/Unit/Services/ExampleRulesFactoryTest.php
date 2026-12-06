<?php

declare(strict_types=1);

use AIArmada\Cart\Testing\ExampleRulesFactory;

it('advertises every supported key and creates its default rule', function (): void {
    $factory = new ExampleRulesFactory;
    $keys = $factory->getAvailableKeys();

    expect($keys)->toEqualCanonicalizing([
        'min_order_discount',
        'bulk_quantity_discount',
        'user_role_discount',
        'time_based_discount',
        'category_discount',
        'first_time_customer',
        'day_of_week_discount',
        'seasonal_discount',
        'voucher_min_order',
        'free_shipping_threshold',
    ]);

    foreach ($keys as $key) {
        $rules = $factory->createRules($key);

        expect($factory->canCreateRules($key))->toBeTrue()
            ->and($rules)->toHaveCount(1)
            ->and($rules[0])->toBeCallable();
    }
});

it('creates configured rules', function (string $key, array $metadata): void {
    $rules = (new ExampleRulesFactory)->createRules($key, $metadata);

    expect($rules)->toHaveCount(1)
        ->and($rules[0])->toBeCallable();
})->with([
    ['min_order_discount', ['min_amount' => 150]],
    ['bulk_quantity_discount', ['min_quantity' => 5]],
    ['time_based_discount', ['start_time' => '10:00', 'end_time' => '16:00']],
    ['category_discount', ['category' => 'books']],
    ['seasonal_discount', ['season' => 'summer']],
]);

it('rejects unknown rule factory keys', function (): void {
    $factory = new ExampleRulesFactory;

    expect($factory->canCreateRules('unknown_key'))->toBeFalse();
    expect(fn () => $factory->createRules('unknown_key'))
        ->toThrow(InvalidArgumentException::class, 'Unknown rule factory key: unknown_key');
});
