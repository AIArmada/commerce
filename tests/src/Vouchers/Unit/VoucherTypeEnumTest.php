<?php

declare(strict_types=1);

use AIArmada\Vouchers\Data\VoucherType;

it('preserves voucher type values, presentation and discount execution semantics', function (): void {
    expect(VoucherType::cases())->toHaveCount(7);

    foreach ([
        [VoucherType::Percentage, 'percentage', 'Percentage Discount', 'primary', 'Reduces cart total by a percentage', false, true, false, false],
        [VoucherType::Fixed, 'fixed', 'Fixed Amount Discount', 'success', 'Reduces cart total by a fixed amount', false, true, false, false],
        [VoucherType::FreeShipping, 'free_shipping', 'Free Shipping', 'info', 'Removes shipping costs', false, true, false, false],
        [VoucherType::BuyXGetY, 'buy_x_get_y', 'Buy X Get Y', 'warning', 'Buy a quantity of items and get other items free or discounted', true, true, false, true],
        [VoucherType::Tiered, 'tiered', 'Tiered Discount', 'violet', 'Discount increases based on cart value thresholds', true, true, false, false],
        [VoucherType::Bundle, 'bundle', 'Bundle Discount', 'rose', 'Discount when specific products are purchased together', true, true, false, true],
        [VoucherType::Cashback, 'cashback', 'Cashback', 'amber', 'Credits balance to wallet after purchase completion', true, false, true, false],
    ] as [$type, $value, $label, $color, $description, $compound, $atCheckout, $postCheckout, $itemLevel]) {
        expect($type->value)->toBe($value)
            ->and($type->label())->toBe($label)
            ->and($type->color())->toBe($color)
            ->and($type->description())->toBe($description)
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
