<?php

declare(strict_types=1);

namespace AIArmada\Products\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Products\Models\Attribute;
use AIArmada\Products\Models\AttributeGroup;
use AIArmada\Products\Models\AttributeSet;
use AIArmada\Products\Models\Category;
use AIArmada\Products\Models\Collection;
use AIArmada\Products\Models\Product;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final readonly class SyncCatalogRelationships
{
    /** @param array<int, mixed> $ids */
    public function syncAttributeGroups(Attribute $record, array $ids): void
    {
        DB::transaction(function () use ($record, $ids): void {
            $owner = OwnerContext::resolve();

            if (OwnerScopeConfigFactory::fromConfig('products.owner')->enabled) {
                OwnerContext::assertResolvedOrExplicitGlobal($owner);
            }

            $locked = Attribute::query()->forOwner($owner, false)
                ->whereKey($record->getKey())->lockForUpdate()->firstOrFail();

            $ids = $this->normalizeIds($ids, 'groups');
            $allowed = AttributeGroup::query()->forOwner()->whereKey($ids)->pluck('id')->all();
            $this->assertAllowed($ids, $allowed, 'groups');
            $existing = DB::table('product_attribute_attribute_group')->where('attribute_id', $locked->getKey())->pluck('attribute_group_id')->all();
            $detached = array_values(array_diff($existing, $ids));

            if ($detached !== []) {
                DB::table('product_attribute_attribute_group')->where('attribute_id', $locked->getKey())->whereIn('attribute_group_id', $detached)->delete();
            }

            $attached = array_values(array_diff($ids, $existing));

            if ($attached !== []) {
                $now = CarbonImmutable::now();
                DB::table('product_attribute_attribute_group')->insert(array_map(static fn (string $id): array => ['id' => (string) Str::orderedUuid(), 'attribute_id' => $locked->getKey(), 'attribute_group_id' => $id, 'created_at' => $now, 'updated_at' => $now], $attached));
            }
        }, 3);
    }

    /** @param array<int, mixed> $ids */
    public function syncGroupAttributes(AttributeGroup $record, array $ids): void
    {
        DB::transaction(function () use ($record, $ids): void {
            $owner = OwnerContext::resolve();

            if (OwnerScopeConfigFactory::fromConfig('products.owner')->enabled) {
                OwnerContext::assertResolvedOrExplicitGlobal($owner);
            }

            $locked = AttributeGroup::query()->forOwner($owner, false)
                ->whereKey($record->getKey())->lockForUpdate()->firstOrFail();

            $ids = $this->normalizeIds($ids, 'groupAttributes');
            $allowed = Attribute::query()->forOwner()->whereKey($ids)->pluck('id')->all();
            $this->assertAllowed($ids, $allowed, 'groupAttributes');
            $existing = DB::table('product_attribute_attribute_group')->where('attribute_group_id', $locked->getKey())->pluck('attribute_id')->all();
            $detached = array_values(array_diff($existing, $ids));

            if ($detached !== []) {
                DB::table('product_attribute_attribute_group')->where('attribute_group_id', $locked->getKey())->whereIn('attribute_id', $detached)->delete();
            }

            $attached = array_values(array_diff($ids, $existing));

            if ($attached !== []) {
                $now = CarbonImmutable::now();
                DB::table('product_attribute_attribute_group')->insert(array_map(static fn (string $id): array => ['id' => (string) Str::orderedUuid(), 'attribute_group_id' => $locked->getKey(), 'attribute_id' => $id, 'created_at' => $now, 'updated_at' => $now], $attached));
            }
        }, 3);
    }

    /** @param array<int, mixed> $ids */
    public function syncSetAttributes(AttributeSet $record, array $ids): void
    {
        DB::transaction(function () use ($record, $ids): void {
            $owner = OwnerContext::resolve();

            if (OwnerScopeConfigFactory::fromConfig('products.owner')->enabled) {
                OwnerContext::assertResolvedOrExplicitGlobal($owner);
            }

            $locked = AttributeSet::query()->forOwner($owner, false)
                ->whereKey($record->getKey())->lockForUpdate()->firstOrFail();

            $ids = $this->normalizeIds($ids, 'setAttributes');
            $allowed = Attribute::query()->forOwner()->whereKey($ids)->pluck('id')->all();
            $this->assertAllowed($ids, $allowed, 'setAttributes');
            $existing = DB::table('product_attribute_attribute_set')->where('attribute_set_id', $locked->getKey())->pluck('attribute_id')->all();
            $detached = array_values(array_diff($existing, $ids));

            if ($detached !== []) {
                DB::table('product_attribute_attribute_set')->where('attribute_set_id', $locked->getKey())->whereIn('attribute_id', $detached)->delete();
            }

            $attached = array_values(array_diff($ids, $existing));

            if ($attached !== []) {
                $now = CarbonImmutable::now();
                DB::table('product_attribute_attribute_set')->insert(array_map(static fn (string $id): array => ['id' => (string) Str::orderedUuid(), 'attribute_set_id' => $locked->getKey(), 'attribute_id' => $id, 'created_at' => $now, 'updated_at' => $now], $attached));
            }
        }, 3);
    }

    /** @param array<int, mixed> $ids */
    public function syncSetGroups(AttributeSet $record, array $ids): void
    {
        DB::transaction(function () use ($record, $ids): void {
            $owner = OwnerContext::resolve();

            if (OwnerScopeConfigFactory::fromConfig('products.owner')->enabled) {
                OwnerContext::assertResolvedOrExplicitGlobal($owner);
            }

            $locked = AttributeSet::query()->forOwner($owner, false)
                ->whereKey($record->getKey())->lockForUpdate()->firstOrFail();

            $ids = $this->normalizeIds($ids, 'groups');
            $allowed = AttributeGroup::query()->forOwner()->whereKey($ids)->pluck('id')->all();
            $this->assertAllowed($ids, $allowed, 'groups');
            $existing = DB::table('product_attribute_group_attribute_set')->where('attribute_set_id', $locked->getKey())->pluck('attribute_group_id')->all();
            $detached = array_values(array_diff($existing, $ids));

            if ($detached !== []) {
                DB::table('product_attribute_group_attribute_set')->where('attribute_set_id', $locked->getKey())->whereIn('attribute_group_id', $detached)->delete();
            }

            $attached = array_values(array_diff($ids, $existing));

            if ($attached !== []) {
                $now = CarbonImmutable::now();
                DB::table('product_attribute_group_attribute_set')->insert(array_map(static fn (string $id): array => ['id' => (string) Str::orderedUuid(), 'attribute_set_id' => $locked->getKey(), 'attribute_group_id' => $id, 'created_at' => $now, 'updated_at' => $now], $attached));
            }
        }, 3);
    }

    /** @param array<int, mixed> $ids */
    public function syncCollectionProducts(Collection $record, array $ids): void
    {
        DB::transaction(function () use ($record, $ids): void {
            $owner = OwnerContext::resolve();

            if (OwnerScopeConfigFactory::fromConfig('products.owner')->enabled) {
                OwnerContext::assertResolvedOrExplicitGlobal($owner);
            }

            $locked = Collection::query()->forOwner($owner, false)
                ->whereKey($record->getKey())->lockForUpdate()->firstOrFail();

            if (! $locked->isManual()) {
                throw ValidationException::withMessages(['products' => 'Only manual collections accept explicit product membership.']);
            }

            $ids = $this->normalizeIds($ids, 'products');
            $allowed = Product::query()->forOwner()->whereKey($ids)->pluck('id')->all();
            $this->assertAllowed($ids, $allowed, 'products');
            $existing = DB::table('collection_product')->where('collection_id', $locked->getKey())->pluck('product_id')->all();
            $detached = array_values(array_diff($existing, $ids));

            if ($detached !== []) {
                DB::table('collection_product')->where('collection_id', $locked->getKey())->whereIn('product_id', $detached)->delete();
            }

            $attached = array_values(array_diff($ids, $existing));

            if ($attached !== []) {
                $now = CarbonImmutable::now();
                DB::table('collection_product')->insert(array_map(static fn (string $id): array => ['collection_id' => $locked->getKey(), 'product_id' => $id, 'created_at' => $now, 'updated_at' => $now], $attached));
            }
        }, 3);
    }

    /** @param array<int, mixed> $ids */
    public function syncProductCategories(Product $record, array $ids, bool $add = false): void
    {
        DB::transaction(function () use ($record, $ids, $add): void {
            $owner = OwnerContext::resolve();

            if (OwnerScopeConfigFactory::fromConfig('products.owner')->enabled) {
                OwnerContext::assertResolvedOrExplicitGlobal($owner);
            }

            $locked = Product::query()->forOwner($owner, false)
                ->whereKey($record->getKey())->lockForUpdate()->firstOrFail();

            $ids = $this->normalizeIds($ids, 'categories');
            $allowed = Category::query()->forOwner()->whereKey($ids)->pluck('id')->all();
            $this->assertAllowed($ids, $allowed, 'categories');
            $existing = DB::table('category_product')->where('product_id', $locked->getKey())->pluck('category_id')->all();

            if (! $add) {
                $detached = array_values(array_diff($existing, $ids));

                if ($detached !== []) {
                    DB::table('category_product')->where('product_id', $locked->getKey())->whereIn('category_id', $detached)->delete();
                }
            }

            $attached = array_values(array_diff($ids, $existing));

            if ($attached !== []) {
                $now = CarbonImmutable::now();
                DB::table('category_product')->insert(array_map(static fn (string $id): array => ['product_id' => $locked->getKey(), 'category_id' => $id, 'created_at' => $now, 'updated_at' => $now], $attached));
            }
        }, 3);
    }

    /**
     * @param  array<int, mixed>  $ids
     * @return list<string>
     */
    private function normalizeIds(array $ids, string $field): array
    {
        foreach ($ids as $id) {
            if (! is_string($id) || ! Str::isUuid($id)) {
                throw ValidationException::withMessages([$field => 'Invalid catalog record identifier.']);
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param  list<string>  $ids
     * @param  array<int, mixed>  $allowed
     */
    private function assertAllowed(array $ids, array $allowed, string $field): void
    {
        if (count($ids) !== count($allowed)) {
            throw ValidationException::withMessages([$field => 'One or more selected records are invalid for the current owner scope.']);
        }
    }
}
