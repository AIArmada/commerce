<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Concerns\HasCommerceAudit;
use AIArmada\Pricing\Models\PriceList;
use AIArmada\Pricing\Models\PriceTier;
use Illuminate\Support\Str;
use OwenIt\Auditing\Contracts\Auditable;

describe('PriceTier Model - Extended Tests', function (): void {
    it('is auditable using commerce audit trait', function (): void {
        $traits = class_uses_recursive(PriceTier::class);

        expect($traits)->toContain(HasCommerceAudit::class)
            ->and(in_array(Auditable::class, class_implements(PriceTier::class), true))->toBeTrue();
    });

    describe('appliesTo', function (): void {
        it('enforces inclusive quantity boundaries', function (): void {
            $tier = new PriceTier([
                'min_quantity' => 10,
                'max_quantity' => 50,
                'amount' => 900,
            ]);

            expect($tier->appliesTo(10))->toBeTrue()
                ->and($tier->appliesTo(25))->toBeTrue()
                ->and($tier->appliesTo(50))->toBeTrue()
                ->and($tier->appliesTo(5))->toBeFalse()
                ->and($tier->appliesTo(9))->toBeFalse()
                ->and($tier->appliesTo(51))->toBeFalse()
                ->and($tier->appliesTo(100))->toBeFalse();
        });

        it('returns true for any quantity above min when max is null', function (): void {
            $tier = new PriceTier([
                'min_quantity' => 50,
                'max_quantity' => null,
                'amount' => 800,
            ]);

            expect($tier->appliesTo(50))->toBeTrue()
                ->and($tier->appliesTo(100))->toBeTrue()
                ->and($tier->appliesTo(1000))->toBeTrue()
                ->and($tier->appliesTo(49))->toBeFalse()
                ->and($tier->getDescription())->toBe('50+ units');
        });
    });

    describe('getDescription', function (): void {
        it('returns range description when max_quantity is set', function (): void {
            $tier = new PriceTier([
                'min_quantity' => 10,
                'max_quantity' => 49,
                'amount' => 900,
            ]);

            expect($tier->getDescription())->toBe('10-49 units');
        });

        it('returns single value range when min equals max', function (): void {
            $tier = new PriceTier([
                'min_quantity' => 10,
                'max_quantity' => 10,
                'amount' => 900,
            ]);

            expect($tier->getDescription())->toBe('10-10 units');
        });
    });

    describe('getDiscountDescription', function (): void {
        it('returns percentage discount description', function (): void {
            $tier = new PriceTier;
            $tier->min_quantity = 10;
            $tier->amount = 900;
            $tier->discount_type = 'percentage';
            $tier->discount_value = 10;

            expect($tier->getDiscountDescription())->toBe('10% off');
        });

        it('returns fixed discount description', function (): void {
            $tier = new PriceTier;
            $tier->min_quantity = 10;
            $tier->amount = 900;
            $tier->discount_type = 'fixed';
            $tier->discount_value = 500;

            expect($tier->getDiscountDescription())->toBe('RM5.00 off');
        });

        it('returns null when no discount type', function (): void {
            $tier = new PriceTier([
                'min_quantity' => 10,
                'amount' => 900,
            ]);

            expect($tier->getDiscountDescription())->toBeNull();
        });

        it('returns null when no discount value', function (): void {
            $tier = new PriceTier;
            $tier->min_quantity = 10;
            $tier->amount = 900;
            $tier->discount_type = 'percentage';
            $tier->discount_value = null;

            expect($tier->getDiscountDescription())->toBeNull();
        });

        it('returns null for unknown discount type', function (): void {
            $tier = new PriceTier;
            $tier->min_quantity = 10;
            $tier->amount = 900;
            $tier->discount_type = 'unknown';
            $tier->discount_value = 10;

            expect($tier->getDiscountDescription())->toBeNull();
        });
    });

    describe('scopes', function (): void {
        it('orders persisted tiers and filters them by quantity', function (): void {
            $priceList = PriceList::create([
                'name' => 'Test List',
                'slug' => 'tier-scope-' . uniqid(),
                'currency' => 'MYR',
                'is_active' => true,
            ]);

            $itemId = (string) Str::uuid();

            foreach ([[50, null, 800], [10, 49, 900], [1, 9, 1000]] as [$min, $max, $amount]) {
                PriceTier::create([
                    'price_list_id' => $priceList->id,
                    'tierable_type' => 'TestProduct',
                    'tierable_id' => $itemId,
                    'min_quantity' => $min,
                    'max_quantity' => $max,
                    'amount' => $amount,
                    'currency' => 'MYR',
                ]);
            }

            $allTiers = PriceTier::where('tierable_id', $itemId)->ordered()->get();
            $tiers = PriceTier::where('tierable_id', $itemId)->forQuantity(25)->get();

            expect($allTiers->pluck('min_quantity')->all())->toBe([1, 10, 50])
                ->and($allTiers->pluck('amount')->all())->toBe([1000, 900, 800])
                ->and($allTiers->last()->max_quantity)->toBeNull()
                ->and($tiers->pluck('id')->all())->toBe([$allTiers[1]->id])
                ->and($tiers->first()->min_quantity)->toBe(10)
                ->and($tiers->first()->amount)->toBe(900);
        });
    });

    it('has the expected tier defaults', function (): void {
        $tier = new PriceTier;

        expect($tier->min_quantity)->toBe(1)
            ->and($tier->currency)->toBe('MYR')
            ->and($tier->getTable())->toBe(config('pricing.database.tables.price_tiers', 'price_tiers'));
    });

    it('persists tier quantities and amounts as integers', function (): void {
        $priceList = PriceList::create([
            'name' => 'Test List',
            'slug' => 'tier-cast-' . uniqid(),
            'currency' => 'MYR',
            'is_active' => true,
        ]);

        $tier = PriceTier::create([
            'price_list_id' => $priceList->id,
            'tierable_type' => 'TestProduct',
            'tierable_id' => (string) Str::uuid(),
            'min_quantity' => '10',
            'max_quantity' => '50',
            'amount' => '900',
            'currency' => 'MYR',
        ])->refresh();

        expect($tier->min_quantity)->toBe(10)
            ->and($tier->max_quantity)->toBe(50)
            ->and($tier->amount)->toBe(900)
            ->and($tier->priceList)->toBeInstanceOf(PriceList::class)
            ->and($tier->priceList->id)->toBe($priceList->id);
    });
});
