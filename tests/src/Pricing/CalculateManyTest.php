<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Contracts\Priceable;
use AIArmada\CommerceSupport\Targeting\TargetingEngine;
use AIArmada\Pricing\Actions\ApplyPromotionalAdjustment;
use AIArmada\Pricing\Models\Price;
use AIArmada\Pricing\Models\PriceList;
use AIArmada\Pricing\Models\PriceTier;
use AIArmada\Pricing\Services\PriceCalculator;
use AIArmada\Pricing\Support\CustomerPriceResolver;
use AIArmada\Pricing\Support\PromotionalPriceResolver;
use AIArmada\Pricing\Support\SegmentPriceResolver;
use AIArmada\Pricing\Support\TierResolver;
use AIArmada\Products\Models\Product;
use AIArmada\Promotions\Contracts\PromotionServiceInterface;
use AIArmada\Promotions\Enums\PromotionType;
use AIArmada\Promotions\Models\Promotion;
use AIArmada\Promotions\Services\PromotionService;
use Illuminate\Support\Facades\DB;

class BatchPricingItem implements Priceable
{
    public function __construct(
        private string $id,
        private int $basePrice,
    ) {}

    public function getBuyableIdentifier(): string
    {
        return $this->id;
    }

    public function getBasePrice(): int
    {
        return $this->basePrice;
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
}

beforeEach(function (): void {
    $this->calculator = new PriceCalculator(
        new TierResolver,
        new PromotionalPriceResolver(new ApplyPromotionalAdjustment),
        new CustomerPriceResolver,
        new SegmentPriceResolver,
    );
});

it('matches per-line results and resolves the default list once', function (): void {
    $list = PriceList::create([
        'name' => 'Batch List',
        'slug' => 'batch-list-' . uniqid(),
        'currency' => 'MYR',
        'is_default' => true,
        'is_active' => true,
    ]);

    $lines = [];
    $expected = [];

    foreach (['batch-a', 'batch-b', 'batch-c'] as $index => $key) {
        $itemId = $key . '-' . uniqid();

        Price::create([
            'price_list_id' => $list->id,
            'priceable_type' => BatchPricingItem::class,
            'priceable_id' => $itemId,
            'amount' => 1000 * ($index + 1),
            'currency' => 'MYR',
        ]);

        $lines[] = ['item' => new BatchPricingItem($itemId, 9000), 'quantity' => 1];
        $expected[] = 1000 * ($index + 1);
    }

    DB::enableQueryLog();
    $results = $this->calculator->calculateMany($lines);
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($results)->toHaveCount(3);

    foreach ($results as $index => $result) {
        expect($result->finalPrice)->toBe($expected[$index])
            ->and($result->discountSource)->toBe('Price List');
    }

    $defaultListQueries = array_values(array_filter(
        $queries,
        fn (array $query): bool => str_contains($query['query'], 'price_lists') && str_contains($query['query'], 'is_default'),
    ));

    expect($defaultListQueries)->toHaveCount(1);
});

it('resolves an explicit price list once in batch mode', function (): void {
    $list = PriceList::create([
        'name' => 'Explicit List',
        'slug' => 'explicit-list-' . uniqid(),
        'currency' => 'MYR',
        'is_default' => false,
        'is_active' => true,
    ]);

    $itemId = 'explicit-' . uniqid();

    Price::create([
        'price_list_id' => $list->id,
        'priceable_type' => BatchPricingItem::class,
        'priceable_id' => $itemId,
        'amount' => 2500,
        'currency' => 'MYR',
    ]);

    $item = new BatchPricingItem($itemId, 9000);
    DB::enableQueryLog();

    $results = $this->calculator->calculateMany(
        [['item' => $item], ['item' => $item], ['item' => $item]],
        ['price_list_id' => $list->id],
    );

    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($results)->toHaveCount(3);

    foreach ($results as $result) {
        expect($result->finalPrice)->toBe(2500)
            ->and($result->priceListName)->toBe('Explicit List');
    }

    $listQueries = array_values(array_filter(
        $queries,
        fn (array $query): bool => str_contains($query['query'], 'price_lists'),
    ));

    expect($listQueries)->toHaveCount(1);
});

it('does not resolve price lists for empty batches', function (): void {
    DB::enableQueryLog();

    expect($this->calculator->calculateMany([]))->toBe([]);

    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($queries)->toBe([]);
});

it('prefetches price rows for every line in a bounded number of queries', function (): void {
    $list = PriceList::create([
        'name' => 'Bounded Batch List',
        'slug' => 'bounded-batch-list-' . uniqid(),
        'currency' => 'MYR',
        'is_default' => true,
        'is_active' => true,
    ]);

    $lines = [];

    for ($index = 0; $index < 20; $index++) {
        $itemId = 'bounded-' . $index . '-' . uniqid();

        Price::create([
            'price_list_id' => $list->id,
            'priceable_type' => BatchPricingItem::class,
            'priceable_id' => $itemId,
            'amount' => 500 + $index,
            'currency' => 'MYR',
        ]);

        $lines[] = ['item' => new BatchPricingItem($itemId, 9000)];
    }

    DB::enableQueryLog();
    $results = $this->calculator->calculateMany($lines);
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    $priceRowQueries = array_filter(
        $queries,
        fn (array $query): bool => str_contains($query['query'], 'from "prices"')
            && ! str_contains($query['query'], 'count('),
    );

    expect($results)->toHaveCount(20)
        ->and($priceRowQueries)->toHaveCount(1);

    foreach ($results as $index => $result) {
        expect($result->finalPrice)->toBe(500 + $index);
    }
});

it('returns results identical to single-line calculation across pricing contexts', function (): void {
    config()->set('pricing.features.owner.enabled', false);

    $calculator = $this->calculator;

    $assertParity = function (Priceable $item, int $quantity, array $context) use ($calculator): void {
        $single = $calculator->calculate($item, $quantity, $context);
        $batch = $calculator->calculateMany([['item' => $item, 'quantity' => $quantity]], $context)[0];

        expect($batch)->toEqual($single);
    };

    $list = PriceList::create([
        'name' => 'Parity List',
        'slug' => 'parity-list-' . uniqid(),
        'currency' => 'MYR',
        'is_default' => true,
        'is_active' => true,
    ]);

    $listItem = new BatchPricingItem('parity-list-' . uniqid(), 5000);
    Price::create([
        'price_list_id' => $list->id,
        'priceable_type' => BatchPricingItem::class,
        'priceable_id' => $listItem->getBuyableIdentifier(),
        'amount' => 4000,
        'currency' => 'MYR',
    ]);

    $assertParity($listItem, 1, []);

    $customerId = 'customer-' . uniqid();
    $customerList = PriceList::create([
        'name' => 'Parity Customer List',
        'slug' => 'parity-customer-list-' . uniqid(),
        'currency' => 'MYR',
        'customer_id' => $customerId,
        'is_active' => true,
    ]);

    $customerItem = new BatchPricingItem('parity-customer-' . uniqid(), 5000);
    Price::create([
        'price_list_id' => $customerList->id,
        'priceable_type' => BatchPricingItem::class,
        'priceable_id' => $customerItem->getBuyableIdentifier(),
        'amount' => 3500,
        'currency' => 'MYR',
    ]);

    $assertParity($customerItem, 1, ['customer_id' => $customerId]);

    $segmentId = 'segment-' . uniqid();
    $segmentList = PriceList::create([
        'name' => 'Parity Segment List',
        'slug' => 'parity-segment-list-' . uniqid(),
        'currency' => 'MYR',
        'segment_id' => $segmentId,
        'is_active' => true,
    ]);

    $segmentItem = new BatchPricingItem('parity-segment-' . uniqid(), 5000);
    Price::create([
        'price_list_id' => $segmentList->id,
        'priceable_type' => BatchPricingItem::class,
        'priceable_id' => $segmentItem->getBuyableIdentifier(),
        'amount' => 3000,
        'currency' => 'MYR',
    ]);

    $assertParity($segmentItem, 1, ['segment_ids' => [$segmentId]]);

    $tierItem = new BatchPricingItem('parity-tier-' . uniqid(), 5000);
    PriceTier::create([
        'price_list_id' => $list->id,
        'tierable_type' => BatchPricingItem::class,
        'tierable_id' => $tierItem->getBuyableIdentifier(),
        'min_quantity' => 5,
        'amount' => 4200,
        'currency' => 'MYR',
        'is_active' => true,
    ]);

    $assertParity($tierItem, 5, []);

    $quantityItem = new BatchPricingItem('parity-quantity-' . uniqid(), 5000);
    Price::create([
        'price_list_id' => $list->id,
        'priceable_type' => BatchPricingItem::class,
        'priceable_id' => $quantityItem->getBuyableIdentifier(),
        'amount' => 4500,
        'currency' => 'MYR',
        'min_quantity' => 1,
    ]);
    Price::create([
        'price_list_id' => $list->id,
        'priceable_type' => BatchPricingItem::class,
        'priceable_id' => $quantityItem->getBuyableIdentifier(),
        'amount' => 3800,
        'currency' => 'MYR',
        'min_quantity' => 10,
    ]);

    $assertParity($quantityItem, 12, []);

    app()->instance(PromotionServiceInterface::class, new PromotionService(new TargetingEngine));

    $promotionItem = new BatchPricingItem('parity-promotion-' . uniqid(), 5000);
    Promotion::create([
        'name' => 'Parity Promotion',
        'type' => PromotionType::Percentage,
        'discount_value' => 10,
        'is_active' => true,
        'conditions' => [
            'mode' => 'all',
            'rules' => [
                ['type' => 'product_in_cart', 'operator' => 'in', 'values' => [$promotionItem->getBuyableIdentifier()]],
            ],
        ],
    ]);

    $assertParity($promotionItem, 1, []);
});

it('reports bounded per-line query counts for a twenty-line batch', function (): void {
    config()->set('pricing.features.owner.enabled', false);

    $list = PriceList::create([
        'name' => 'Query Count List',
        'slug' => 'query-count-list-' . uniqid(),
        'currency' => 'MYR',
        'is_default' => true,
        'is_active' => true,
    ]);

    $lines = [];
    $tierLines = [];

    for ($index = 0; $index < 20; $index++) {
        $item = new BatchPricingItem('query-count-' . $index . '-' . uniqid(), 9000);

        Price::create([
            'price_list_id' => $list->id,
            'priceable_type' => BatchPricingItem::class,
            'priceable_id' => $item->getBuyableIdentifier(),
            'amount' => 1000 + $index,
            'currency' => 'MYR',
        ]);

        PriceTier::create([
            'price_list_id' => $list->id,
            'tierable_type' => BatchPricingItem::class,
            'tierable_id' => $item->getBuyableIdentifier(),
            'min_quantity' => 5,
            'amount' => 800 + $index,
            'currency' => 'MYR',
            'is_active' => true,
        ]);

        $lines[] = ['item' => $item, 'quantity' => 1];
        $tierLines[] = ['item' => $item, 'quantity' => 5];
    }

    $countQueries = function (callable $callback, string $fragment): int {
        DB::flushQueryLog();
        DB::enableQueryLog();

        $callback();

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        return count(array_filter(
            $queries,
            fn (array $query): bool => str_contains($query['query'], $fragment),
        ));
    };

    $priceRowQueries = $countQueries(
        fn () => $this->calculator->calculateMany($lines),
        'from "prices"',
    );

    $tierQueries = $countQueries(
        fn () => $this->calculator->calculateMany($tierLines),
        'from "price_tiers"',
    );

    $promotionQueries = $countQueries(
        fn () => $this->calculator->calculateMany($lines),
        'from "promotions"',
    );

    $customerQueries = $countQueries(
        fn () => $this->calculator->calculateMany($lines, ['customer_id' => 'query-count-customer']),
        'customer_price_lists',
    );

    $segmentQueries = $countQueries(
        fn () => $this->calculator->calculateMany($lines, ['segment_ids' => ['query-count-segment']]),
        'segment_id',
    );

    app()->instance(PromotionServiceInterface::class, new PromotionService(new TargetingEngine));

    Promotion::create([
        'name' => 'Query Count Promotion',
        'type' => PromotionType::Percentage,
        'discount_value' => 10,
        'is_active' => true,
        'conditions' => [
            'mode' => 'all',
            'rules' => [
                ['type' => 'product_in_cart', 'operator' => 'in', 'values' => [$lines[0]['item']->getBuyableIdentifier()]],
            ],
        ],
    ]);

    $promotionQueriesWithService = $countQueries(
        fn () => $this->calculator->calculateMany($lines),
        'from "promotions"',
    );

    expect($priceRowQueries)->toBe(1)
        ->and($tierQueries)->toBe(20)
        ->and($promotionQueries)->toBe(0)
        ->and($customerQueries)->toBe(20)
        ->and($segmentQueries)->toBe(21)
        ->and($promotionQueriesWithService)->toBe(20);
});

it('keeps owner-scoped batch results identical to single-line results', function (): void {
    config()->set('pricing.features.owner.enabled', true);
    config()->set('pricing.features.owner.include_global', false);

    $list = PriceList::create([
        'name' => 'Owned Parity List',
        'slug' => 'owned-parity-list-' . uniqid(),
        'currency' => 'MYR',
        'is_default' => true,
        'is_active' => true,
    ]);

    $product = Product::factory()->create(['price' => 5000]);

    Price::create([
        'price_list_id' => $list->id,
        'priceable_type' => $product->getMorphClass(),
        'priceable_id' => $product->getKey(),
        'amount' => 4200,
        'currency' => 'MYR',
    ]);

    $single = $this->calculator->calculate($product);
    $batch = $this->calculator->calculateMany([['item' => $product]])[0];

    expect($batch)->toEqual($single)
        ->and($batch->finalPrice)->toBe(4200);
});
