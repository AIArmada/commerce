<?php

declare(strict_types=1);

namespace AIArmada\Products\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Products\Models\Product;
use AIArmada\Products\Models\Variant;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final readonly class SaveVariant
{
    /** @param array<string, mixed> $attributes */
    public function create(Product $product, array $attributes): Variant
    {
        return DB::transaction(function () use ($product, $attributes): Variant {
            $parent = $this->lockProduct($product);

            $created = $parent->variants()->create(Arr::except($attributes, ['id', 'product_id', 'owner_type', 'owner_id']));

            if (! $created->exists) {
                throw new RuntimeException('Catalog record creation was cancelled.');
            }

            return $created;
        });
    }

    /** @param array<string, mixed> $attributes */
    public function update(Product $product, Variant $record, array $attributes): Variant
    {
        return DB::transaction(function () use ($product, $record, $attributes): Variant {
            $parent = $this->lockProduct($product);
            $locked = $parent->variants()->whereKey($record->getKey())->lockForUpdate()->firstOrFail();
            if (! $locked->update(Arr::except($attributes, ['id', 'product_id', 'owner_type', 'owner_id']))) {
                throw new RuntimeException('Catalog record update was cancelled.');
            }

            return $locked;
        });
    }

    public function delete(Product $product, Variant $record): bool
    {
        return DB::transaction(function () use ($product, $record): bool {
            $parent = $this->lockProduct($product);
            $locked = $parent->variants()->whereKey($record->getKey())->lockForUpdate()->firstOrFail();

            if (! $locked->delete()) {
                throw new RuntimeException('Catalog record deletion was cancelled.');
            }

            return true;
        });
    }

    private function lockProduct(Product $product): Product
    {
        $query = Product::query();

        if (OwnerScopeConfigFactory::fromConfig('products.owner')->enabled) {
            $owner = OwnerContext::resolve();
            OwnerContext::assertResolvedOrExplicitGlobal($owner);
            $query->forOwner($owner, false);
        }

        return $query->whereKey($product->getKey())->lockForUpdate()->firstOrFail();
    }
}
