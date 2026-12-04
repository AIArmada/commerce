<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Contracts\Priceable;
use AIArmada\Pricing\Actions\ApplyPromotionalAdjustment;
use AIArmada\Pricing\Models\Price;
use AIArmada\Pricing\Models\PriceList;
use AIArmada\Pricing\Services\PriceCalculator;
use AIArmada\Pricing\Support\CustomerPriceResolver;
use AIArmada\Pricing\Support\PromotionalPriceResolver;
use AIArmada\Pricing\Support\ResolvesEffectiveAt;
use AIArmada\Pricing\Support\SegmentPriceResolver;
use AIArmada\Pricing\Support\TierResolver;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function (): void {
    config(['pricing.owner.enabled' => false]);
});

it('treats deactivated price lists and prices as inactive', function (): void {
    $priceList = PriceList::create([
        'name' => 'Deactivated List',
        'slug' => 'deactivated-list-' . uniqid(),
        'currency' => 'MYR',
        'deactivated_at' => CarbonImmutable::now()->subMinute(),
    ]);

    expect($priceList->isActive())->toBeFalse()
        ->and(PriceList::query()->active()->whereKey($priceList->id)->exists())->toBeFalse();

    $activeList = PriceList::create([
        'name' => 'Active List',
        'slug' => 'active-list-' . uniqid(),
        'currency' => 'MYR',
    ]);
    $price = Price::create([
        'price_list_id' => $activeList->id,
        'priceable_type' => 'TestProduct',
        'priceable_id' => (string) Str::uuid(),
        'amount' => 5000,
        'currency' => 'MYR',
        'deactivated_at' => CarbonImmutable::now()->subMinute(),
    ]);

    expect($price->isActive())->toBeFalse()
        ->and(Price::query()->active()->whereKey($price->id)->exists())->toBeFalse();
});

it('excludes deactivated lists and prices during calculator resolution', function (): void {
    $item = new class implements Priceable
    {
        public function getBuyableIdentifier(): string
        {
            return '01920000-0000-7000-8000-000000004801';
        }

        public function getBasePrice(): int
        {
            return 10000;
        }

        public function getComparePrice(): ?int
        {
            return null;
        }

        public function isOnSale(): bool
        {
            return false;
        }

        public function getDiscountPercentage(): ?float
        {
            return null;
        }
    };

    $deactivatedList = PriceList::create([
        'name' => 'Deactivated Resolution List',
        'slug' => 'deactivated-resolution-list-' . uniqid(),
        'currency' => 'MYR',
        'deactivated_at' => CarbonImmutable::now()->subMinute(),
    ]);
    Price::create([
        'price_list_id' => $deactivatedList->id,
        'priceable_type' => $item::class,
        'priceable_id' => $item->getBuyableIdentifier(),
        'amount' => 5000,
        'currency' => 'MYR',
    ]);

    $activeList = PriceList::create([
        'name' => 'Deactivated Resolution Price List',
        'slug' => 'deactivated-resolution-price-list-' . uniqid(),
        'currency' => 'MYR',
    ]);
    Price::create([
        'price_list_id' => $activeList->id,
        'priceable_type' => $item::class,
        'priceable_id' => $item->getBuyableIdentifier(),
        'amount' => 4000,
        'currency' => 'MYR',
        'deactivated_at' => CarbonImmutable::now()->subMinute(),
    ]);

    $calculator = new PriceCalculator(
        new TierResolver,
        new PromotionalPriceResolver(new ApplyPromotionalAdjustment),
        new CustomerPriceResolver,
        new SegmentPriceResolver,
    );

    expect($calculator->calculate($item, 1, ['price_list_id' => $deactivatedList->id])->finalPrice)->toBe(10000)
        ->and($calculator->calculate($item, 1, ['price_list_id' => $activeList->id])->finalPrice)->toBe(10000);
});

it('keeps exactly one default list by making the latest saved default the winner', function (): void {
    $first = PriceList::create([
        'name' => 'First Default',
        'slug' => 'first-default-' . uniqid(),
        'currency' => 'MYR',
        'is_default' => true,
    ]);
    $second = PriceList::create([
        'name' => 'Second Default',
        'slug' => 'second-default-' . uniqid(),
        'currency' => 'MYR',
        'is_default' => true,
    ]);

    expect($first->fresh()->is_default)->toBeFalse()
        ->and($second->fresh()->is_default)->toBeTrue()
        ->and(PriceList::query()->default()->get())->toHaveCount(1);
});

it('rejects duplicate default lists at the database boundary', function (): void {
    $first = PriceList::create([
        'name' => 'Canonical Default',
        'slug' => 'canonical-default',
        'currency' => 'MYR',
        'is_default' => true,
    ]);

    expect(fn () => DB::transaction(fn () => PriceList::withoutEvents(fn () => PriceList::create([
        'name' => 'Duplicate Default',
        'slug' => 'duplicate-default',
        'currency' => 'MYR',
        'is_default' => true,
    ]))))->toThrow(UniqueConstraintViolationException::class);

    expect($first->fresh()->is_default)->toBeTrue()
        ->and(PriceList::query()->default()->count())->toBe(1);
});

it('uses one effective-at parser across pricing resolvers', function (): void {
    $parser = new class
    {
        use ResolvesEffectiveAt;

        /**
         * @param  array<string, mixed>  $context
         */
        public function parse(array $context): CarbonImmutable
        {
            return $this->resolveEffectiveAt($context);
        }
    };

    $effectiveAt = CarbonImmutable::parse('2025-01-04 10:00:00');

    expect($parser->parse(['effective_at' => $effectiveAt]))->toEqual($effectiveAt)
        ->and($parser->parse(['effective_at' => $effectiveAt->toIso8601String()]))->toEqual($effectiveAt)
        ->and($parser->parse(['effective_at' => $effectiveAt->getTimestamp()]))->toEqual($effectiveAt);
});
