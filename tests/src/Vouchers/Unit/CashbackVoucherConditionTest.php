<?php

declare(strict_types=1);

use AIArmada\Cart\Cart;
use AIArmada\Cart\Testing\InMemoryStorage;
use AIArmada\Vouchers\Compound\Conditions\CashbackVoucherCondition;
use AIArmada\Vouchers\Data\VoucherData;
use AIArmada\Vouchers\Data\VoucherStatus;
use AIArmada\Vouchers\Data\VoucherType;

/**
 * Create a test cart with a specified total value.
 *
 * @param  int  $totalValue  Total cart value in cents
 * @param  int  $quantity  Number of items (for per-item cashback tests)
 */
function createCashbackTestCart(int $totalValue, int $quantity = 1): Cart
{
    $storage = new InMemoryStorage;
    $cart = new Cart($storage, 'test-cashback', events: null);

    $pricePerItem = (int) ($totalValue / $quantity);

    $cart->add(
        id: 'PRODUCT-001',
        name: 'Product',
        price: $pricePerItem,
        quantity: $quantity,
        attributes: ['sku' => 'PRODUCT-001']
    );

    return $cart;
}

/**
 * Create a cashback voucher data object for testing.
 */
function createCashbackVoucherDataFor(
    int $rate = 500,
    string $rateType = 'percentage',
    ?int $maxCashback = null,
    ?int $minOrderValue = null,
    string $creditTo = 'wallet',
    int $creditDelayHours = 168,
    bool $requiresOrderCompletion = true
): VoucherData {
    return new VoucherData(
        id: 'test-cashback-voucher',
        code: 'CASHBACK',
        name: 'Cashback Reward',
        description: 'Earn cashback on your purchase',
        type: VoucherType::Cashback,
        value: 0,
        valueConfig: [
            'rate' => $rate,
            'rate_type' => $rateType,
            'max_cashback' => $maxCashback,
            'min_order_value' => $minOrderValue,
            'credit_to' => $creditTo,
            'credit_delay_hours' => $creditDelayHours,
            'requires_order_completion' => $requiresOrderCompletion,
        ],
        creditDestination: $creditTo,
        creditDelayHours: $creditDelayHours,
        currency: 'USD',
        minCartValue: null,
        maxDiscount: null,
        usageLimit: null,
        usageLimitPerUser: null,
        allowsManualRedemption: true,
        ownerId: null,
        ownerType: null,
        startsAt: null,
        expiresAt: null,
        status: VoucherStatus::Active,
        targetDefinition: null,
        metadata: []
    );
}

describe('CashbackVoucherCondition', function (): void {
    it('exposes the voucher identity and cashback configuration', function (): void {
        $voucher = createCashbackVoucherDataFor();
        $condition = new CashbackVoucherCondition($voucher, $voucher->valueConfig);

        expect($condition->getName())->toBe('voucher_CASHBACK')
            ->and($condition->getVoucher())->toBe($voucher)
            ->and($condition->getVoucherCode())->toBe('CASHBACK')
            ->and($condition->getValueConfig())->toBe($voucher->valueConfig);
    });

    describe('discount calculation', function (): void {
        it('returns zero discount at checkout', function (): void {
            $voucher = createCashbackVoucherDataFor(rate: 500);
            $condition = new CashbackVoucherCondition($voucher, $voucher->valueConfig);

            $cart = createCashbackTestCart(10000);

            expect($condition->calculateDiscount($cart))->toBe(0);
        });
    });

    describe('cashback calculation', function (): void {
        it('calculates percentage cashback', function (): void {
            $voucher = createCashbackVoucherDataFor(rate: 500, rateType: 'percentage');
            $condition = new CashbackVoucherCondition($voucher, $voucher->valueConfig);

            $cart = createCashbackTestCart(10000);

            expect($condition->calculateCashback($cart))->toBe(500);
        });

        it('calculates fixed cashback', function (): void {
            $voucher = createCashbackVoucherDataFor(rate: 1000, rateType: 'fixed');
            $condition = new CashbackVoucherCondition($voucher, $voucher->valueConfig);

            $cart = createCashbackTestCart(5000);

            expect($condition->calculateCashback($cart))->toBe(1000);
        });

        it('calculates per-item cashback', function (): void {
            $voucher = createCashbackVoucherDataFor(rate: 100, rateType: 'per_item');
            $condition = new CashbackVoucherCondition($voucher, $voucher->valueConfig);

            $cart = createCashbackTestCart(5000, quantity: 5);

            expect($condition->calculateCashback($cart))->toBe(500);
        });

        it('respects max cashback limit', function (): void {
            $voucher = createCashbackVoucherDataFor(
                rate: 1000,
                rateType: 'percentage',
                maxCashback: 500
            );
            $condition = new CashbackVoucherCondition($voucher, $voucher->valueConfig);

            $cart = createCashbackTestCart(10000);

            expect($condition->calculateCashback($cart))->toBe(500);
        });

        it('returns zero when requirements not met', function (): void {
            $voucher = createCashbackVoucherDataFor(
                rate: 500,
                rateType: 'percentage',
                minOrderValue: 10000
            );
            $condition = new CashbackVoucherCondition($voucher, $voucher->valueConfig);

            $cart = createCashbackTestCart(5000);

            expect($condition->calculateCashback($cart))->toBe(0);
        });
    });

    describe('requirement checking', function (): void {
        it('meets requirements with no minimum', function (): void {
            $voucher = createCashbackVoucherDataFor(minOrderValue: null);
            $condition = new CashbackVoucherCondition($voucher, $voucher->valueConfig);

            $cart = createCashbackTestCart(1000);

            expect($condition->meetsRequirements($cart))->toBeTrue();
        });

        it('meets requirements when above minimum', function (): void {
            $voucher = createCashbackVoucherDataFor(minOrderValue: 5000);
            $condition = new CashbackVoucherCondition($voucher, $voucher->valueConfig);

            $cart = createCashbackTestCart(10000);

            expect($condition->meetsRequirements($cart))->toBeTrue();
        });

        it('does not meet requirements when below minimum', function (): void {
            $voucher = createCashbackVoucherDataFor(minOrderValue: 10000);
            $condition = new CashbackVoucherCondition($voucher, $voucher->valueConfig);

            $cart = createCashbackTestCart(5000);

            expect($condition->meetsRequirements($cart))->toBeFalse();
        });

        it('meets requirements when exactly at minimum', function (): void {
            $voucher = createCashbackVoucherDataFor(minOrderValue: 5000);
            $condition = new CashbackVoucherCondition($voucher, $voucher->valueConfig);

            $cart = createCashbackTestCart(5000);

            expect($condition->meetsRequirements($cart))->toBeTrue();
        });
    });

    it('exposes configured and absent cashback credit limits', function (): void {
        $voucher = createCashbackVoucherDataFor(
            maxCashback: 2500,
            minOrderValue: 5000,
            creditTo: 'wallet',
            creditDelayHours: 48,
            requiresOrderCompletion: true
        );
        $condition = new CashbackVoucherCondition($voucher, $voucher->valueConfig);

        expect($condition->getCreditDestination())->toBe('wallet')
            ->and($condition->getCreditDelayHours())->toBe(48)
            ->and($condition->requiresOrderCompletion())->toBeTrue()
            ->and($condition->getMinOrderValue())->toBe(5000)
            ->and($condition->getMaxCashback())->toBe(2500);

        $unlimited = createCashbackVoucherDataFor();
        $condition = new CashbackVoucherCondition($unlimited, $unlimited->valueConfig);

        expect($condition->getMinOrderValue())->toBeNull()
            ->and($condition->getMaxCashback())->toBeNull();
    });

    describe('cashback config for processing', function (): void {
        it('returns complete cashback config', function (): void {
            $voucher = createCashbackVoucherDataFor(
                rate: 500,
                rateType: 'percentage',
                creditTo: 'wallet',
                creditDelayHours: 168,
                requiresOrderCompletion: true
            );
            $condition = new CashbackVoucherCondition($voucher, $voucher->valueConfig);

            $cart = createCashbackTestCart(10000);

            $config = $condition->getCashbackConfig($cart);

            expect($config['amount'])->toBe(500);
            expect($config['credit_to'])->toBe('wallet');
            expect($config['credit_delay_hours'])->toBe(168);
            expect($config['requires_order_completion'])->toBeTrue();
            expect($config['voucher_id'])->toBe('test-cashback-voucher');
            expect($config['voucher_code'])->toBe('CASHBACK');
        });
    });

    describe('discount description', function (): void {
        it('returns percentage cashback description', function (): void {
            $voucher = createCashbackVoucherDataFor(rate: 500, rateType: 'percentage', creditTo: 'wallet');
            $condition = new CashbackVoucherCondition($voucher, $voucher->valueConfig);

            $cart = createCashbackTestCart(10000);

            expect($condition->getDiscountDescription($cart))->toBe('5% cashback to wallet');
        });

        it('returns fixed cashback description', function (): void {
            $voucher = createCashbackVoucherDataFor(rate: 1000, rateType: 'fixed', creditTo: 'next_order');
            $condition = new CashbackVoucherCondition($voucher, $voucher->valueConfig);

            $cart = createCashbackTestCart(10000);

            expect($condition->getDiscountDescription($cart))->toBe('RM10 cashback to next order');
        });

        it('returns per-item cashback description', function (): void {
            $voucher = createCashbackVoucherDataFor(rate: 100, rateType: 'per_item', creditTo: 'points');
            $condition = new CashbackVoucherCondition($voucher, $voucher->valueConfig);

            $cart = createCashbackTestCart(5000);

            expect($condition->getDiscountDescription($cart))->toBe('RM1 cashback per item to points');
        });
    });
});
