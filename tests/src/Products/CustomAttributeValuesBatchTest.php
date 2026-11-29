<?php

declare(strict_types=1);

use AIArmada\Products\Enums\AttributeType;
use AIArmada\Products\Models\Attribute;
use AIArmada\Products\Models\Product;
use AIArmada\Products\Persistence\CustomAttributeValues;
use Illuminate\Support\Facades\DB;

it('locks the parent and loads requested attribute definitions once', function (): void {
    $product = Product::factory()->create();

    foreach (['color', 'material', 'finish'] as $code) {
        Attribute::create([
            'code' => $code,
            'name' => ucfirst($code),
            'type' => AttributeType::Text,
        ]);
    }

    DB::enableQueryLog();

    app(CustomAttributeValues::class)->setMany($product, [
        'color' => 'Red',
        'material' => 'Steel',
        'finish' => 'Matte',
    ]);

    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    $attributeQueries = array_filter(
        $queries,
        fn (array $query): bool => str_contains($query['query'], 'from "product_attributes"'),
    );

    $productQueries = array_filter(
        $queries,
        fn (array $query): bool => str_contains($query['query'], 'from "products"'),
    );

    expect($attributeQueries)->toHaveCount(4)
        ->and($productQueries)->toHaveCount(4)
        ->and($queries[0]['query'])->toContain('from "products"')
        ->and($queries[1]['query'])->toContain('from "product_attributes"')
        ->and($queries[1]['query'])->toContain('in (')
        ->and($product->attributeValues()->count())->toBe(3);
});
