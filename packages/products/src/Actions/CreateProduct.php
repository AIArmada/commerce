<?php

declare(strict_types=1);

namespace AIArmada\Products\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Products\Models\Product;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final readonly class CreateProduct
{
    /**
     * ProductCreated fires once via the model's $dispatchesEvents mapping.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function execute(array $attributes): Product
    {
        return DB::transaction(function () use ($attributes): Product {
            $data = Arr::except($attributes, ['id', 'owner_type', 'owner_id']);

            if (OwnerScopeConfigFactory::fromConfig('products.owner')->enabled) {
                $owner = OwnerContext::resolve();
                OwnerContext::assertResolvedOrExplicitGlobal($owner);
                $data['owner_type'] = $owner?->getMorphClass();
                $data['owner_id'] = $owner?->getKey();
            }

            $created = Product::query()->create($data);

            if (! $created->exists) {
                throw new RuntimeException('Catalog record creation was cancelled.');
            }

            return $created;
        }, 3);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function __invoke(array $attributes): Product
    {
        return $this->execute($attributes);
    }
}
