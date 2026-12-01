<?php

declare(strict_types=1);

namespace AIArmada\Products\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Products\Models\Product;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final readonly class UpdateProduct
{
    /**
     * ProductUpdated fires once via the model's $dispatchesEvents mapping.
     *
     * @param  array<string, mixed>  $data
     */
    public function execute(Product $product, array $data): Product
    {
        return DB::transaction(function () use ($product, $data): Product {
            $query = Product::query();

            if (OwnerScopeConfigFactory::fromConfig('products.owner')->enabled) {
                $owner = OwnerContext::resolve();
                OwnerContext::assertResolvedOrExplicitGlobal($owner);
                $query->forOwner($owner, false);
            }

            $locked = $query->whereKey($product->getKey())->lockForUpdate()->firstOrFail();
            if (! $locked->update(Arr::except($data, ['id', 'owner_type', 'owner_id']))) {
                throw new RuntimeException('Catalog record update was cancelled.');
            }

            return $locked->refresh();
        }, 3);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function __invoke(Product $product, array $data): Product
    {
        return $this->execute($product, $data);
    }
}
