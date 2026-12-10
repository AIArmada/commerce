<?php

declare(strict_types=1);

namespace AIArmada\Products\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Products\Models\Collection;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final readonly class RebuildCollectionMembership
{
    public function execute(Collection $collection): void
    {
        DB::transaction(function () use ($collection): void {
            $query = Collection::query();

            if (OwnerScopeConfigFactory::fromConfig('products.owner')->enabled) {
                $owner = OwnerContext::resolve();
                OwnerContext::assertResolvedOrExplicitGlobal($owner);
                $query->forOwner($owner, false);
            }

            $locked = $query->whereKey($collection->getKey())->lockForUpdate()->firstOrFail();

            if (! $locked->isAutomatic()) {
                return;
            }

            $locked->matchingProductsQuery()->select('id')->chunkById(500, function ($products) use ($locked): void {
                $ids = $products->pluck('id')->all();
                $existing = DB::table('collection_product')->where('collection_id', $locked->getKey())->whereIn('product_id', $ids)->pluck('product_id')->all();
                $attached = array_values(array_diff($ids, $existing));

                if ($attached !== []) {
                    $now = CarbonImmutable::now();
                    DB::table('collection_product')->insert(array_map(static fn (string $id): array => ['collection_id' => $locked->getKey(), 'product_id' => $id, 'created_at' => $now, 'updated_at' => $now], $attached));
                }
            });

            $locked->products()->newPivotQuery()->select('product_id')->chunkById(500, function ($rows) use ($locked): void {
                $pivotIds = $rows->pluck('product_id')->all();
                $stillMatching = $locked->matchingProductsQuery()->whereIn('id', $pivotIds)->pluck('id')->all();
                $stale = array_values(array_diff($pivotIds, $stillMatching));

                if ($stale !== []) {
                    DB::table('collection_product')->where('collection_id', $locked->getKey())->whereIn('product_id', $stale)->delete();
                }
            }, 'product_id');
        }, 3);
    }
}
