<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Concerns\HasCommerceAudit;
use AIArmada\Pricing\Models\Price;
use AIArmada\Pricing\Models\PriceList;
use Illuminate\Support\Carbon;
use OwenIt\Auditing\Contracts\Auditable;

describe('Price Model - Extended Tests', function (): void {
    it('is auditable using commerce audit trait', function (): void {
        $traits = class_uses_recursive(Price::class);

        expect($traits)->toContain(HasCommerceAudit::class)
            ->and(in_array(Auditable::class, class_implements(Price::class), true))->toBeTrue();
    });

    it('evaluates date restrictions on models and in the active query scope', function (): void {
        $priceList = PriceList::create([
            'name' => 'Test List',
            'slug' => 'scope-test-' . uniqid(),
            'currency' => 'MYR',
            'is_active' => true,
        ]);

        $prefix = uniqid();
        $now = Carbon::now();
        $prices = [];

        foreach ([
            'unrestricted' => [],
            'current' => ['starts_at' => $now->copy()->subDay(), 'ends_at' => $now->copy()->addDay()],
            'future' => ['starts_at' => $now->copy()->addDay()],
            'expired' => ['starts_at' => $now->copy()->subWeek(), 'ends_at' => $now->copy()->subDay()],
            'open-expired' => ['ends_at' => $now->copy()->subDay()],
        ] as $state => $dates) {
            $prices[$state] = Price::create([
                'price_list_id' => $priceList->id,
                'priceable_type' => 'TestProduct',
                'priceable_id' => $state . '-' . $prefix,
                'amount' => 5000,
                'currency' => 'MYR',
                ...$dates,
            ]);
        }

        expect($prices['unrestricted']->isActive())->toBeTrue()
            ->and($prices['current']->isActive())->toBeTrue()
            ->and($prices['future']->isActive())->toBeFalse()
            ->and($prices['expired']->isActive())->toBeFalse()
            ->and($prices['open-expired']->isActive())->toBeFalse();

        $activeIds = Price::where('price_list_id', $priceList->id)->active()->pluck('id')->all();

        expect($activeIds)->toHaveCount(2)
            ->toContain($prices['unrestricted']->id, $prices['current']->id);
    });

    it('calculates discounts only when the comparison amount is greater', function (): void {
        $priceList = PriceList::create([
            'name' => 'Test List',
            'slug' => 'test-disc-' . uniqid(),
            'currency' => 'MYR',
            'is_active' => true,
        ]);

        foreach ([[10000, true, 20.0], [null, false, null], [8000, false, null]] as [$compareAmount, $hasDiscount, $percentage]) {
            $price = Price::create([
                'price_list_id' => $priceList->id,
                'priceable_type' => 'TestProduct',
                'priceable_id' => 'test-disc-' . uniqid(),
                'amount' => 8000,
                'compare_amount' => $compareAmount,
                'currency' => 'MYR',
            ])->refresh();

            expect($price->hasDiscount())->toBe($hasDiscount)
                ->and($price->amount)->toBe(8000)
                ->and($price->compare_amount)->toBe($compareAmount)
                ->and($price->priceList)->toBeInstanceOf(PriceList::class)
                ->and($price->priceList->id)->toBe($priceList->id)
                ->and($price->getDiscountPercentage())->toBe($percentage);
        }
    });

    it('formats minor-unit prices in their own currencies', function (): void {
        foreach ([
            ['MYR', 9999, 'RM99.99'],
            ['USD', 5000, '$50.00'],
            ['SGD', 3000, 'S$30.00'],
            ['THB', 10000, '฿100.00'],
        ] as [$currency, $amount, $expected]) {
            $price = new Price(['amount' => $amount, 'currency' => $currency]);

            expect($price->getFormattedAmount())->toBe($expected);
        }
    });

    describe('scopes', function (): void {
        it('can filter by quantity', function (): void {
            $priceList = PriceList::create([
                'name' => 'Test List',
                'slug' => 'qty-test-' . uniqid(),
                'currency' => 'MYR',
                'is_active' => true,
            ]);

            $prefix = uniqid();

            Price::create([
                'price_list_id' => $priceList->id,
                'priceable_type' => 'TestProduct',
                'priceable_id' => "qty-{$prefix}",
                'amount' => 5000,
                'min_quantity' => 1,
                'currency' => 'MYR',
            ]);

            Price::create([
                'price_list_id' => $priceList->id,
                'priceable_type' => 'TestProduct',
                'priceable_id' => "qty-bulk-{$prefix}",
                'amount' => 4000,
                'min_quantity' => 10,
                'currency' => 'MYR',
            ]);

            $prices = Price::where('priceable_id', 'like', "qty%-{$prefix}")->forQuantity(5)->get();

            expect($prices)->toHaveCount(1)
                ->and($prices->first()->min_quantity)->toBe(1);
        });
    });

    it('has the expected price defaults', function (): void {
        $price = new Price;

        expect($price->min_quantity)->toBe(1)
            ->and($price->currency)->toBe('MYR')
            ->and($price->getTable())->toBe(config('pricing.database.tables.prices', 'prices'));
    });
});
