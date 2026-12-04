<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Concerns\HasCommerceAudit;
use AIArmada\Promotions\Enums\PromotionType;
use AIArmada\Promotions\Models\Promotion;
use OwenIt\Auditing\Contracts\Auditable;

describe('Promotion Model', function (): void {
    it('is auditable using commerce audit trait', function (): void {
        $traits = class_uses_recursive(Promotion::class);

        expect($traits)->toContain(HasCommerceAudit::class)
            ->and(in_array(Auditable::class, class_implements(Promotion::class), true))->toBeTrue();
    });

    describe('Promotion Creation', function (): void {
        it('can create a percentage discount promotion', function (): void {
            $promotion = Promotion::create([
                'name' => '20% Off Sale',
                'code' => 'SALE20-' . uniqid(),
                'type' => PromotionType::Percentage,
                'discount_value' => 20,
                'is_active' => true,
            ]);

            expect($promotion)->toBeInstanceOf(Promotion::class)
                ->and($promotion->name)->toBe('20% Off Sale')
                ->and($promotion->type)->toBe(PromotionType::Percentage);
        });

        it('can create a fixed amount discount promotion', function (): void {
            $promotion = Promotion::create([
                'name' => 'RM10 Off',
                'code' => 'SAVE10-' . uniqid(),
                'type' => PromotionType::Fixed,
                'discount_value' => 1000,
                'is_active' => true,
            ]);

            expect($promotion->type)->toBe(PromotionType::Fixed)
                ->and($promotion->discount_value)->toBe(1000);
        });
    });

    describe('Promotion Usage Limits', function (): void {
        it('can set usage limit', function (): void {
            $promotion = Promotion::create([
                'name' => 'Limited Promo',
                'code' => 'LIMITED-' . uniqid(),
                'type' => PromotionType::Percentage,
                'discount_value' => 1500,
                'usage_limit' => 100,
                'usage_count' => 0,
                'is_active' => true,
            ]);

            expect($promotion->usage_limit)->toBe(100)
                ->and($promotion->usage_count)->toBe(0);
        });
    });

    describe('Promotion Minimum Requirements', function (): void {
        it('can set minimum purchase amount', function (): void {
            $promotion = Promotion::create([
                'name' => 'Min Purchase',
                'code' => 'MINPURCH-' . uniqid(),
                'type' => PromotionType::Percentage,
                'discount_value' => 1000,
                'min_purchase_amount' => 10000,
                'is_active' => true,
            ]);

            expect($promotion->min_purchase_amount)->toBe(10000);
        });

        it('can set minimum quantity', function (): void {
            $promotion = Promotion::create([
                'name' => 'Min Quantity',
                'code' => 'MINQTY-' . uniqid(),
                'type' => PromotionType::Percentage,
                'discount_value' => 1000,
                'min_quantity' => 3,
                'is_active' => true,
            ]);

            expect($promotion->min_quantity)->toBe(3);
        });
    });

    describe('Promotion Stacking', function (): void {
        it('can mark promotion as stackable', function (): void {
            $stackable = Promotion::create([
                'name' => 'Stackable',
                'code' => 'STACK-' . uniqid(),
                'type' => PromotionType::Percentage,
                'discount_value' => 500,
                'is_stackable' => true,
                'is_active' => true,
            ]);

            $nonStackable = Promotion::create([
                'name' => 'Non-Stackable',
                'code' => 'NOSTACK-' . uniqid(),
                'type' => PromotionType::Percentage,
                'discount_value' => 2000,
                'is_stackable' => false,
                'is_active' => true,
            ]);

            expect($stackable->is_stackable)->toBeTrue()
                ->and($nonStackable->is_stackable)->toBeFalse();
        });
    });
});
