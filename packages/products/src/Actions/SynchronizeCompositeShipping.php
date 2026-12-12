<?php

declare(strict_types=1);

namespace AIArmada\Products\Actions;

use AIArmada\Products\Models\Product;
use AIArmada\Products\Models\ProductComponent;
use AIArmada\Products\Support\CompositePackageOperations;

final readonly class SynchronizeCompositeShipping
{
    public function forComponent(ProductComponent $component): void
    {
        if (app(CompositePackageOperations::class)->shippingSyncSuspended()) {
            return;
        }

        $parent = Product::query()->whereKey($component->product_id)->first();

        if ($parent instanceof Product) {
            $parent->save();
        }
    }

    public function forParents(Product $product): void
    {
        if (app(CompositePackageOperations::class)->shippingSyncSuspended()) {
            return;
        }

        ProductComponent::query()
            ->where('component_product_id', $product->getKey())
            ->with('product')
            ->chunkById(100, static function ($references): void {
                foreach ($references as $reference) {
                    /** @var Product|null $product */
                    $product = $reference->product;
                    $product?->save();
                }
            });
    }
}
