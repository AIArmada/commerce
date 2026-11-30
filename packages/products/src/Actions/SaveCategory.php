<?php

declare(strict_types=1);

namespace AIArmada\Products\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Products\Models\Category;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final readonly class SaveCategory
{
    /** @param array<string, mixed> $attributes */
    public function create(array $attributes): Category
    {
        return DB::transaction(function () use ($attributes): Category {
            $data = Arr::except($attributes, ['id', 'owner_type', 'owner_id']);

            if (OwnerScopeConfigFactory::fromConfig('products.owner')->enabled) {
                $owner = OwnerContext::resolve();
                OwnerContext::assertResolvedOrExplicitGlobal($owner);
                $data['owner_type'] = $owner?->getMorphClass();
                $data['owner_id'] = $owner?->getKey();
            }

            $created = Category::query()->create($data);

            if (! $created->exists) {
                throw new RuntimeException('Catalog record creation was cancelled.');
            }

            return $created;
        }, 3);
    }

    /** @param array<string, mixed> $attributes */
    public function update(Category $category, array $attributes): Category
    {
        return DB::transaction(function () use ($category, $attributes): Category {
            $query = Category::query();

            if (OwnerScopeConfigFactory::fromConfig('products.owner')->enabled) {
                $owner = OwnerContext::resolve();
                OwnerContext::assertResolvedOrExplicitGlobal($owner);
                $query->forOwner($owner, false);
            }

            // Serialize concurrent hierarchy moves within the same owner.
            if (array_key_exists('parent_id', $attributes) && $attributes['parent_id'] !== $category->parent_id) {
                (clone $query)->orderBy('id')->lockForUpdate()->pluck('id');
            }

            $locked = $query->whereKey($category->getKey())->lockForUpdate()->firstOrFail();
            if (! $locked->update(Arr::except($attributes, ['id', 'owner_type', 'owner_id']))) {
                throw new RuntimeException('Catalog record update was cancelled.');
            }

            return $locked;
        }, 3);
    }
}
