<?php

declare(strict_types=1);

namespace AIArmada\Products\Actions;

use AIArmada\Products\Models\Product;
use AIArmada\Products\Models\Variant;
use AIArmada\Products\Persistence\CustomAttributeValues;
use Illuminate\Support\Facades\DB;

final class ApplyAttributeChanges
{
    public function __construct(
        private readonly CustomAttributeValues $customAttributeValues,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function execute(Product $product, array $attributes): Product
    {
        return $this->applyToProduct($product, $attributes);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function __invoke(Product $product, array $attributes): Product
    {
        return $this->applyToProduct($product, $attributes);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function forVariant(Variant $variant, array $attributes): Variant
    {
        return $this->applyToVariant($variant, $attributes);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function applyToProduct(Product $product, array $attributes): Product
    {
        return DB::transaction(function () use ($product, $attributes): Product {
            $this->customAttributeValues->setMany($product, $attributes);

            return $product->fresh() ?? $product;
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function applyToVariant(Variant $variant, array $attributes): Variant
    {
        return DB::transaction(function () use ($variant, $attributes): Variant {
            $this->customAttributeValues->setMany($variant, $attributes);

            return $variant->fresh() ?? $variant;
        });
    }
}
