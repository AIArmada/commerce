<?php

declare(strict_types=1);

use AIArmada\Vouchers\Data\VoucherType;

it('preserves voucher type values, presentation and discount execution semantics', function (): void {
    expect(VoucherType::cases())->toHaveCount(7);

    foreach ([
        [VoucherType::Percentage, 'percentage', 'Percentage Discount', 'primary', false, true, false, false],
        [VoucherType::Fixed, 'fixed', 'Fixed Amount Discount', 'success', false, true, false, false],
        [VoucherType::FreeShipping, 'free_shipping', 'Free Shipping', 'info', false, true, false, false],
        [VoucherType::BuyXGetY, 'buy_x_get_y', 'Buy X Get Y', 'warning', true, true, false, true],
        [VoucherType::Tiered, 'tiered', 'Tiered Discount', 'violet', true, true, false, false],
        [VoucherType::Bundle, 'bundle', 'Bundle Discount', 'rose', true, true, false, true],
        [VoucherType::Cashback, 'cashback', 'Cashback', 'amber', true, false, true, false],
    ] as [$type, $value, $label, $color, $compound, $atCheckout, $postCheckout, $itemLevel]) {
        expect($type->value)->toBe($value)
            ->and($type->label())->toBe($label)
            ->and($type->color())->toBe($color)
            ->and($type->isCompound())->toBe($compound)
            ->and($type->appliesAtCheckout())->toBe($atCheckout)
            ->and($type->requiresPostCheckout())->toBe($postCheckout)
            ->and($type->hasItemLevelDiscounts())->toBe($itemLevel);
    }
});

it('partitions the voucher types into simple and compound groups', function (): void {
    expect(VoucherType::simpleTypes())->toHaveCount(3)
        ->toContain(VoucherType::Percentage, VoucherType::Fixed, VoucherType::FreeShipping)
        ->not->toContain(VoucherType::BuyXGetY, VoucherType::Tiered, VoucherType::Bundle, VoucherType::Cashback);

    expect(VoucherType::compoundTypes())->toHaveCount(4)
        ->toContain(VoucherType::BuyXGetY, VoucherType::Tiered, VoucherType::Bundle, VoucherType::Cashback)
        ->not->toContain(VoucherType::Percentage, VoucherType::Fixed, VoucherType::FreeShipping);
});
