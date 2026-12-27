<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Tests\Fixtures\TestOwner;
use AIArmada\Products\Actions\RebuildCollectionMembership;
use AIArmada\Products\Actions\SaveCollection;
use AIArmada\Products\Actions\SyncCatalogRelationships;
use AIArmada\Products\Enums\ProductStatus;
use AIArmada\Products\Models\Category;
use AIArmada\Products\Models\Collection;
use AIArmada\Products\Models\Product;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Spatie\Tags\Tag;

describe('Collection Model', function (): void {
    beforeEach(function (): void {
        Schema::dropIfExists('test_owners');

        Schema::create('test_owners', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->timestamps();
        });

        config()->set('products.owner.enabled', false);

        app()->instance(OwnerResolverInterface::class, new class implements OwnerResolverInterface
        {
            public function resolve(): ?RecordReference
            {
                return null;
            }
        });
    });

    it('rejects foreign category rules rather than silently widening a collection', function (): void {
        config()->set('products.owner.enabled', true);
        config()->set('products.owner.auto_assign_on_create', true);

        $ownerA = TestOwner::query()->create(['name' => 'Rule Owner A']);
        $ownerB = TestOwner::query()->create(['name' => 'Rule Owner B']);

        $category = OwnerContext::withOwner($ownerB, static fn (): Category => Category::query()->create(['name' => 'Foreign Category']));

        OwnerContext::withOwner($ownerA, static function () use ($category): void {
            $action = app(SaveCollection::class);

            $collection = $action->create(['name' => 'Local Collection', 'type' => 'automatic']);

            expect(fn () => $action->update($collection, [
                'name' => 'Changed',
                'conditions' => [['field' => 'category', 'value' => $category->getKey()]],
            ]))->toThrow(ValidationException::class);

            expect($collection->fresh()->name)->toBe('Local Collection');
        });
    });

    it('rejects cross-owner relationship updates without detaching existing membership', function (): void {
        config()->set('products.owner.enabled', true);
        config()->set('products.owner.include_global', false);
        config()->set('products.owner.auto_assign_on_create', true);

        $ownerA = TestOwner::query()->create(['name' => 'Membership Owner A']);
        $ownerB = TestOwner::query()->create(['name' => 'Membership Owner B']);

        $foreign = OwnerContext::withOwner($ownerB, static fn (): Product => Product::query()->create(['name' => 'Foreign Membership', 'price' => 1000]));

        OwnerContext::withOwner($ownerA, static function () use ($foreign): void {
            $collection = app(SaveCollection::class)->create(['name' => 'Manual Membership']);
            $local = Product::query()->create(['name' => 'Local Membership', 'price' => 1000]);
            $action = app(SyncCatalogRelationships::class);

            $action->syncCollectionProducts($collection, [$local->getKey()]);

            expect(fn () => $action->syncCollectionProducts($collection, [$foreign->getKey()]))
                ->toThrow(ValidationException::class);

            expect($collection->products()->pluck('id')->all())->toBe([$local->getKey()]);
        });
    });

    describe('Collection Creation', function (): void {
        it('can create a collection', function (): void {
            $collection = Collection::create([
                'name' => 'New Arrivals 2024',
            ]);

            expect($collection->refresh())->toBeInstanceOf(Collection::class)
                ->and($collection->name)->toBe('New Arrivals 2024')
                ->and($collection->slug)->toBe('new-arrivals-2024')
                ->and($collection->type)->toBe('manual')
                ->and($collection->visibility)->toBe('catalog')
                ->and($collection->is_featured)->toBeFalse()
                ->and($collection->position)->toBe(0);
        });
    });

    describe('Type Helpers', function (): void {
        it('can check if collection is manual', function (): void {
            $manual = Collection::create(['name' => 'Manual Collection', 'type' => 'manual']);
            $automatic = Collection::create(['name' => 'Automatic Collection', 'type' => 'automatic']);

            expect($manual->isManual())->toBeTrue()
                ->and($automatic->isManual())->toBeFalse()
                ->and($automatic->isAutomatic())->toBeTrue()
                ->and($manual->isAutomatic())->toBeFalse();
        });
    });

    describe('Product Relationship', function (): void {
        it('can attach products to a collection', function (): void {
            $collection = Collection::create(['name' => 'Products Collection']);
            $product1 = Product::create(['name' => 'Product 1', 'price' => 1000, 'status' => ProductStatus::Active]);
            $product2 = Product::create(['name' => 'Product 2', 'price' => 2000, 'status' => ProductStatus::Active]);

            $collection->products()->attach([$product1->id, $product2->id]);

            expect($collection->products)->toHaveCount(2);
        });

        it('can get matching products for manual collection', function (): void {
            $collection = Collection::create(['name' => 'Manual Products', 'type' => 'manual']);
            $product = Product::create(['name' => 'Manual Product', 'price' => 1500, 'status' => ProductStatus::Active]);

            $collection->products()->attach($product->id);

            $matchingProducts = $collection->getMatchingProducts();

            expect($matchingProducts)->toHaveCount(1)
                ->and($matchingProducts->first()->id)->toBe($product->id);
        });

        it('can get matching products for automatic collection with conditions', function (): void {
            $collection = Collection::create([
                'name' => 'Auto Featured',
                'type' => 'automatic',
                'conditions' => [
                    ['field' => 'is_featured', 'operator' => '=', 'value' => true],
                ],
            ]);

            $included = Product::create(['name' => 'Featured Product', 'price' => 3000, 'status' => ProductStatus::Active, 'is_featured' => true]);
            $excluded = Product::create(['name' => 'Not Featured', 'price' => 2000, 'status' => ProductStatus::Active, 'is_featured' => false]);

            $matchingProducts = $collection->getMatchingProducts();

            expect($matchingProducts->contains('id', $included->id))->toBeTrue()
                ->and($matchingProducts->contains('id', $excluded->id))->toBeFalse();
        });

        it('does not leak products across owners for automatic collections', function (): void {
            config()->set('products.owner.enabled', true);
            config()->set('products.owner.include_global', true);
            config()->set('products.owner.auto_assign_on_create', false);

            $ownerA = TestOwner::query()->create(['name' => 'Owner A']);
            $ownerB = TestOwner::query()->create(['name' => 'Owner B']);

            $collection = OwnerContext::withOwner($ownerA, static function () use ($ownerA): Collection {
                return Collection::create([
                    'owner_type' => $ownerA->getMorphClass(),
                    'owner_id' => $ownerA->getKey(),
                    'name' => 'Owner A Featured',
                    'type' => 'automatic',
                    'conditions' => [
                        ['field' => 'is_featured', 'operator' => '=', 'value' => true],
                    ],
                ]);
            });

            $ownerAProduct = OwnerContext::withOwner($ownerA, static function () use ($ownerA): Product {
                return Product::create([
                    'owner_type' => $ownerA->getMorphClass(),
                    'owner_id' => $ownerA->getKey(),
                    'name' => 'Owner A Featured Product',
                    'price' => 3000,
                    'status' => ProductStatus::Active,
                    'is_featured' => true,
                ]);
            });

            $ownerBProduct = OwnerContext::withOwner($ownerB, static function () use ($ownerB): Product {
                return Product::create([
                    'owner_type' => $ownerB->getMorphClass(),
                    'owner_id' => $ownerB->getKey(),
                    'name' => 'Owner B Featured Product',
                    'price' => 3000,
                    'status' => ProductStatus::Active,
                    'is_featured' => true,
                ]);
            });

            $globalProduct = OwnerContext::withOwner(null, static function (): Product {
                return Product::create([
                    'name' => 'Global Featured Product',
                    'price' => 3000,
                    'status' => ProductStatus::Active,
                    'is_featured' => true,
                ]);
            });

            $matchingProducts = $collection->getMatchingProducts();

            expect($matchingProducts->contains('id', $ownerAProduct->id))->toBeTrue()
                ->and($matchingProducts->contains('id', $ownerBProduct->id))->toBeFalse()
                ->and($matchingProducts->contains('id', $globalProduct->id))->toBeTrue();
        });

        it('filters manual collection products to same owner and global', function (): void {
            config()->set('products.owner.enabled', true);
            config()->set('products.owner.include_global', true);
            config()->set('products.owner.auto_assign_on_create', false);

            $ownerA = TestOwner::query()->create(['name' => 'Owner A']);
            $ownerB = TestOwner::query()->create(['name' => 'Owner B']);

            $collection = OwnerContext::withOwner($ownerA, static function () use ($ownerA): Collection {
                return Collection::create([
                    'owner_type' => $ownerA->getMorphClass(),
                    'owner_id' => $ownerA->getKey(),
                    'name' => 'Owner A Manual',
                    'type' => 'manual',
                ]);
            });

            $ownerAProduct = OwnerContext::withOwner($ownerA, static function () use ($ownerA): Product {
                return Product::create([
                    'owner_type' => $ownerA->getMorphClass(),
                    'owner_id' => $ownerA->getKey(),
                    'name' => 'Owner A Product',
                    'price' => 1000,
                    'status' => ProductStatus::Active,
                ]);
            });

            $ownerBProduct = OwnerContext::withOwner($ownerB, static function () use ($ownerB): Product {
                return Product::create([
                    'owner_type' => $ownerB->getMorphClass(),
                    'owner_id' => $ownerB->getKey(),
                    'name' => 'Owner B Product',
                    'price' => 1000,
                    'status' => ProductStatus::Active,
                ]);
            });

            $globalProduct = OwnerContext::withOwner(null, static function (): Product {
                return Product::create([
                    'name' => 'Global Product',
                    'price' => 1000,
                    'status' => ProductStatus::Active,
                ]);
            });

            $collection->products()->attach([$ownerAProduct->id, $ownerBProduct->id, $globalProduct->id]);

            $matchingProducts = $collection->getMatchingProducts();

            expect($matchingProducts->contains('id', $ownerAProduct->id))->toBeTrue()
                ->and($matchingProducts->contains('id', $ownerBProduct->id))->toBeFalse()
                ->and($matchingProducts->contains('id', $globalProduct->id))->toBeTrue();
        });
    });

    describe('Automatic Collection Conditions', function (): void {
        it('applies price_min condition', function (): void {
            $collection = Collection::create([
                'name' => 'Price Min Collection',
                'type' => 'automatic',
                'conditions' => [
                    ['field' => 'price_min', 'value' => 2000],
                ],
            ]);

            $included = Product::create(['name' => 'Expensive Product', 'price' => 3000, 'status' => ProductStatus::Active]);
            $excluded = Product::create(['name' => 'Cheap Product', 'price' => 500, 'status' => ProductStatus::Active]);

            $matchingProducts = $collection->getMatchingProducts();

            expect($matchingProducts->contains('id', $included->id))->toBeTrue()
                ->and($matchingProducts->contains('id', $excluded->id))->toBeFalse();
        });

        it('applies price_max condition', function (): void {
            $collection = Collection::create([
                'name' => 'Price Max Collection',
                'type' => 'automatic',
                'conditions' => [
                    ['field' => 'price_max', 'value' => 1500],
                ],
            ]);

            $included = Product::create(['name' => 'Budget Product', 'price' => 1000, 'status' => ProductStatus::Active]);
            $excluded = Product::create(['name' => 'Premium Product', 'price' => 5000, 'status' => ProductStatus::Active]);

            $matchingProducts = $collection->getMatchingProducts();

            expect($matchingProducts->contains('id', $included->id))->toBeTrue()
                ->and($matchingProducts->contains('id', $excluded->id))->toBeFalse();
        });

        it('applies type condition', function (): void {
            $collection = Collection::create([
                'name' => 'Digital Collection',
                'type' => 'automatic',
                'conditions' => [
                    ['field' => 'type', 'value' => 'digital'],
                ],
            ]);

            $included = Product::create(['name' => 'Digital Product', 'price' => 500, 'status' => ProductStatus::Active, 'type' => 'digital']);
            $excluded = Product::create(['name' => 'Physical Product', 'price' => 800, 'status' => ProductStatus::Active, 'type' => 'simple']);

            $matchingProducts = $collection->getMatchingProducts();

            expect($matchingProducts->contains('id', $included->id))->toBeTrue()
                ->and($matchingProducts->contains('id', $excluded->id))->toBeFalse();
        });

        it('handles empty conditions', function (): void {
            $collection = Collection::create([
                'name' => 'No Conditions',
                'type' => 'automatic',
                'conditions' => [],
            ]);

            Product::create(['name' => 'Any Product', 'price' => 1000, 'status' => ProductStatus::Active]);

            $matchingProducts = $collection->getMatchingProducts();

            expect($matchingProducts->count())->toBeGreaterThanOrEqual(1);
        });

    });

    describe('RebuildCollectionMembership', function (): void {
        it('does nothing for manual collections', function (): void {
            $collection = Collection::create(['name' => 'Manual Rebuild', 'type' => 'manual']);
            $product = Product::create(['name' => 'Manual Rebuild Product', 'price' => 1000, 'status' => ProductStatus::Active]);

            $collection->products()->attach($product->id);
            app(RebuildCollectionMembership::class)->execute($collection);

            expect($collection->products)->toHaveCount(1);
        });

        it('syncs products for automatic collections', function (): void {
            $collection = Collection::create([
                'name' => 'Auto Rebuild',
                'type' => 'automatic',
                'conditions' => [
                    ['field' => 'is_featured', 'value' => true],
                ],
            ]);

            Product::create(['name' => 'Featured Rebuild', 'price' => 2000, 'status' => ProductStatus::Active, 'is_featured' => true]);

            app(RebuildCollectionMembership::class)->execute($collection);

            expect($collection->products()->count())->toBeGreaterThanOrEqual(1);
        });
    });

    describe('Scheduling Helpers', function (): void {
        it('checks if collection is published', function (): void {
            $published = Collection::create([
                'name' => 'Published Collection',
                'published_at' => now()->subDay(),
            ]);

            expect($published->isPublished())->toBeTrue();
        });

        it('returns false for unpublished collection', function (): void {
            $unpublished = Collection::create([
                'name' => 'Unpublished Collection',
                'status' => 'hidden',
            ]);

            expect($unpublished->isPublished())->toBeFalse();
        });

        it('returns false if published_at is in the future', function (): void {
            $scheduled = Collection::create([
                'name' => 'Future Collection',
                'published_at' => now()->addDays(5),
            ]);

            expect($scheduled->isPublished())->toBeFalse();
        });

        it('returns false if unpublished_at has passed', function (): void {
            $expired = Collection::create([
                'name' => 'Expired Collection',
                'published_at' => now()->subDays(10),
                'unpublished_at' => now()->subDay(),
            ]);

            expect($expired->isPublished())->toBeFalse();
        });

        it('checks if collection is scheduled', function (): void {
            $scheduled = Collection::create([
                'name' => 'Scheduled Collection',
                'published_at' => now()->addWeek(),
            ]);

            $notScheduled = Collection::create([
                'name' => 'Not Scheduled',
                'published_at' => now()->subDay(),
            ]);

            expect($scheduled->isScheduled())->toBeTrue()
                ->and($notScheduled->isScheduled())->toBeFalse();
        });
    });

    describe('Scopes', function (): void {
        it('can filter visible collections', function (): void {
            Collection::create(['name' => 'Visible Scope 1']);
            Collection::create(['name' => 'Visible Scope 2']);
            Collection::create(['name' => 'Hidden Scope', 'status' => 'hidden']);

            expect(Collection::visible()->count())->toBeGreaterThanOrEqual(2);
        });

        it('can filter featured collections', function (): void {
            Collection::create(['name' => 'Featured Scope', 'is_featured' => true]);
            Collection::create(['name' => 'Not Featured Scope', 'is_featured' => false]);

            expect(Collection::featured()->count())->toBeGreaterThanOrEqual(1);
        });

        it('can filter published collections', function (): void {
            Collection::create([
                'name' => 'Published Scope',
                'published_at' => now()->subDay(),
            ]);

            expect(Collection::published()->count())->toBeGreaterThanOrEqual(1);
        });

        it('can filter manual collections', function (): void {
            Collection::create(['name' => 'Manual Scope', 'type' => 'manual']);
            Collection::create(['name' => 'Auto Scope', 'type' => 'automatic']);

            expect(Collection::manual()->count())->toBeGreaterThanOrEqual(1);
        });

        it('can filter automatic collections', function (): void {
            Collection::create(['name' => 'Manual Scope 2', 'type' => 'manual']);
            Collection::create(['name' => 'Auto Scope 2', 'type' => 'automatic']);

            expect(Collection::automatic()->count())->toBeGreaterThanOrEqual(1);
        });

        it('can order collections by position', function (): void {
            Collection::create(['name' => 'Position 2', 'position' => 2]);
            Collection::create(['name' => 'Position 1', 'position' => 1]);
            Collection::create(['name' => 'Position 3', 'position' => 3]);

            $ordered = Collection::ordered()->get();

            expect($ordered->first()->name)->toBe('Position 1');
        });
    });

    describe('Deletion', function (): void {
        it('detaches products when collection is deleted', function (): void {
            $collection = Collection::create(['name' => 'Delete Collection']);
            $product = Product::create(['name' => 'Delete Collection Product', 'price' => 1000, 'status' => ProductStatus::Active]);

            $collection->products()->attach($product->id);
            $collectionId = $collection->id;

            $collection->delete();

            expect(DB::table('collection_product')->where('collection_id', $collectionId)->count())->toBe(0);
        });
    });

    describe('Media Collections', function (): void {
        it('registers hero and banner media collections', function (): void {
            $collection = Collection::create(['name' => 'Media Collection']);

            $mediaCollections = collect($collection->getRegisteredMediaCollections());

            expect($mediaCollections->pluck('name'))->toContain('hero', 'banner');
        });
    });
});

it('validates malformed category identifiers before saving automatic collections', function (): void {
    expect(fn () => app(SaveCollection::class)->create([
        'name' => 'Malformed category',
        'type' => 'automatic',
        'conditions' => [['field' => 'category', 'value' => 'invalid']],
    ]))->toThrow(ValidationException::class);
});

it('rejects malformed stored category identifiers before querying the catalog', function (): void {
    $collection = Collection::create([
        'name' => 'Malformed category',
        'type' => 'automatic',
        'conditions' => [['field' => 'category', 'value' => 'invalid']],
    ]);

    expect(fn () => $collection->getMatchingProducts()->all())->toThrow(InvalidArgumentException::class);
});

it('matches translated tag names in the active locale', function (): void {
    config(['tags.tag_model' => Tag::class]);
    app()->setLocale('ms');
    $product = Product::create(['name' => 'Tagged', 'price' => 1000, 'status' => ProductStatus::Active]);
    $product->attachTag('merah');
    $collection = Collection::create([
        'name' => 'Red products',
        'type' => 'automatic',
        'conditions' => [['field' => 'tag', 'value' => 'merah']],
    ]);

    expect($collection->getMatchingProducts()->pluck('id')->all())->toBe([$product->id]);
});
