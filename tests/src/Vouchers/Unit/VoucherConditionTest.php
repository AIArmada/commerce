<?php

declare(strict_types=1);

use AIArmada\Cart\Cart;
use AIArmada\Cart\Conditions\CartCondition;
use AIArmada\Cart\Testing\InMemoryStorage;
use AIArmada\Vouchers\Conditions\VoucherCondition;
use AIArmada\Vouchers\Data\VoucherData;
use AIArmada\Vouchers\Data\VoucherType;
use AIArmada\Vouchers\Data\VoucherValidationResult;
use AIArmada\Vouchers\Facades\Voucher;

it('converts voucher condition to cart condition and back', function (): void {
    $voucherData = VoucherData::fromArray([
        'id' => 1,
        'code' => 'TEST10',
        'name' => 'Test Voucher',
        'type' => VoucherType::Percentage->value,
        'value' => 10,
        'currency' => 'USD',
        'status' => 'active',
    ]);

    $voucherCondition = new VoucherCondition($voucherData, order: 75, dynamic: false);

    $cartCondition = $voucherCondition->toCartCondition();

    expect($cartCondition)->toBeInstanceOf(CartCondition::class)
        ->and($cartCondition->getType())->toBe('voucher')
        ->and($cartCondition->getAttributes()['voucher_code'] ?? null)->toBe('TEST10')
        ->and($cartCondition->getAttributes()['voucher_data']['code'] ?? null)->toBe('TEST10');

    $rehydrated = VoucherCondition::fromCartCondition($cartCondition);

    expect($rehydrated)->toBeInstanceOf(VoucherCondition::class);

    /** @var VoucherCondition $rehydratedVoucher */
    $rehydratedVoucher = $rehydrated;

    expect($rehydratedVoucher->getVoucherCode())->toBe('TEST10')
        ->and($rehydratedVoucher->getOrder())->toBe($cartCondition->getOrder());
});

it('exposes structured target definitions for vouchers', function (): void {
    $voucherData = VoucherData::fromArray([
        'id' => 11,
        'code' => 'META10',
        'name' => 'Metadata Voucher',
        'type' => VoucherType::Fixed->value,
        'value' => 1500,
        'currency' => 'USD',
        'status' => 'active',
        'target_definition' => conditionTargetDefinition('cart@cart_subtotal/aggregate'),
    ]);

    $voucherCondition = new VoucherCondition($voucherData, dynamic: false);

    $cartCondition = $voucherCondition->toCartCondition();
    $target = $cartCondition->getTargetDefinition();

    expect($target->scope->value)->toBe('cart')
        ->and($target->phase->value)->toBe('cart_subtotal')
        ->and($target->application->value)->toBe('aggregate');

    $snapshot = $voucherCondition->toArray();

    expect($snapshot['target_definition'])->toBeArray()
        ->and($snapshot['target_definition']['scope'])->toBe('cart')
        ->and($snapshot['target_definition']['phase'])->toBe('cart_subtotal')
        ->and($snapshot['target_definition']['application'])->toBe('aggregate');
});

it('exposes the voucher maximum discount as a cart condition cap', function (): void {
    $voucherData = VoucherData::fromArray([
        'id' => 12,
        'code' => 'CAP50',
        'name' => 'Capped Voucher',
        'type' => VoucherType::Percentage->value,
        'value' => 5000,
        'max_discount' => 1500,
        'currency' => 'USD',
        'status' => 'active',
    ]);

    $cartCondition = (new VoucherCondition($voucherData, dynamic: false))->toCartCondition();

    expect($cartCondition->getValue())->toBe('-50%')
        ->and($cartCondition->getMaxDiscount())->toBe(1500)
        ->and($cartCondition->apply(10000))->toBe(8500)
        ->and($cartCondition->apply(3000))->toBe(1500)
        ->and($cartCondition->apply(2000))->toBe(1000);
});

it('supports overriding the target definition via voucher metadata', function (): void {
    $voucherData = VoucherData::fromArray([
        'id' => 22,
        'code' => 'ITEMSVOUCHER',
        'name' => 'Items Voucher',
        'type' => VoucherType::Percentage->value,
        'value' => 5,
        'currency' => 'USD',
        'status' => 'active',
        'target_definition' => conditionTargetDefinition('items@item_discount/per-item'),
    ]);

    $voucherCondition = new VoucherCondition($voucherData, dynamic: false);

    $target = $voucherCondition->toCartCondition()->getTargetDefinition();

    expect($target->scope->value)->toBe('items')
        ->and($target->phase->value)->toBe('item_discount')
        ->and($target->application->value)->toBe('per-item');
});

it('uses the default condition target when target definition only contains eligibility targeting', function (): void {
    $voucherData = VoucherData::fromArray([
        'id' => 33,
        'code' => 'ELIGIBILITYONLY',
        'name' => 'Eligibility Only Voucher',
        'type' => VoucherType::Percentage->value,
        'value' => 500,
        'currency' => 'USD',
        'status' => 'active',
        'target_definition' => [
            'targeting' => [
                'mode' => 'all',
                'rules' => [
                    ['type' => 'cart_quantity', 'operator' => '>=', 'value' => 2],
                ],
            ],
        ],
    ]);

    $voucherCondition = new VoucherCondition($voucherData, dynamic: false);

    $target = $voucherCondition->toCartCondition()->getTargetDefinition();

    expect($target->scope->value)->toBe('cart')
        ->and($target->phase->value)->toBe('cart_subtotal')
        ->and($target->application->value)->toBe('aggregate');
});

it('rejects a dynamic voucher condition after its terms change', function (): void {
    $cart = new Cart(new InMemoryStorage, 'voucher-term-validation');
    $voucher = VoucherData::fromArray(['id' => 'selected', 'code' => 'TEST', 'value' => 100]);
    $condition = new VoucherCondition($voucher);

    Voucher::shouldReceive('validate')->with('TEST', $cart)->twice()->andReturn(
        VoucherValidationResult::valid(['voucher' => [...$voucher->toArray(), 'value' => 50]]),
        VoucherValidationResult::valid(['voucher' => $voucher->toArray()]),
    );

    expect($condition->validateVoucher($cart))->toBeFalse()
        ->and($condition->validateVoucher($cart))->toBeTrue();
});
