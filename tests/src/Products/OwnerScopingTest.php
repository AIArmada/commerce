<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Support\EloquentRecordReference;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Tests\Fixtures\TestOwner;
use AIArmada\Products\Models\Attribute;
use AIArmada\Products\Models\Category;
use AIArmada\Products\Models\Collection;
use AIArmada\Products\Models\Product;
use AIArmada\Products\Models\Variant;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    Schema::dropIfExists('test_owners');

    Schema::create('test_owners', function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->string('name');
        $table->timestamps();
    });

    config()->set('products.features.owner.enabled', true);
    config()->set('products.features.owner.include_global', true);
    config()->set('products.features.owner.auto_assign_on_create', true);

    app()->instance(OwnerResolverInterface::class, new class implements OwnerResolverInterface
    {
        public function resolve(): ?RecordReference
        {
            return null;
        }
    });
});

it('scopes Product::forOwner() to current owner plus global', function (): void {
    config()->set('products.features.owner.auto_assign_on_create', false);

    $ownerA = TestOwner::query()->create(['name' => 'Owner A']);
    $ownerB = TestOwner::query()->create(['name' => 'Owner B']);

    $productA = OwnerContext::withOwner($ownerA, static function () use ($ownerA): Product {
        return Product::query()->create([
            'owner_type' => $ownerA->getMorphClass(),
            'owner_id' => $ownerA->getKey(),
            'name' => 'A',
            'price' => 1000,
        ]);
    });

    $productB = OwnerContext::withOwner($ownerB, static function () use ($ownerB): Product {
        return Product::query()->create([
            'owner_type' => $ownerB->getMorphClass(),
            'owner_id' => $ownerB->getKey(),
            'name' => 'B',
            'price' => 1000,
        ]);
    });

    $productGlobal = OwnerContext::withOwner(null, static function (): Product {
        return Product::query()->create([
            'owner_type' => null,
            'owner_id' => null,
            'name' => 'G',
            'price' => 1000,
        ]);
    });

    expect(fn () => Product::query()->create([
        'owner_type' => $ownerA->getMorphClass(),
        'owner_id' => null,
        'name' => 'CORRUPT',
        'price' => 1000,
    ]))->toThrow(InvalidArgumentException::class);

    app()->instance(OwnerResolverInterface::class, new class($ownerA) implements OwnerResolverInterface
    {
        public function __construct(
            private readonly ?Model $owner,
        ) {}

        public function resolve(): ?RecordReference
        {
            return EloquentRecordReference::fromModel($this->owner);
        }
    });

    $ids = Product::query()->forOwner()->pluck('id')->all();

    expect($ids)
        ->toContain($productA->id)
        ->toContain($productGlobal->id)
        ->not->toContain($productB->id);
});

it('returns strict global-only when explicit global context is active', function (): void {
    config()->set('products.features.owner.auto_assign_on_create', false);

    $ownerA = TestOwner::query()->create(['name' => 'Owner A']);

    $productA = OwnerContext::withOwner($ownerA, static function () use ($ownerA): Product {
        return Product::query()->create([
            'owner_type' => $ownerA->getMorphClass(),
            'owner_id' => $ownerA->getKey(),
            'name' => 'A',
            'price' => 1000,
        ]);
    });

    $productGlobal = OwnerContext::withOwner(null, static function (): Product {
        return Product::query()->create([
            'owner_type' => null,
            'owner_id' => null,
            'name' => 'G',
            'price' => 1000,
        ]);
    });

    expect(fn () => Product::query()->create([
        'owner_type' => $ownerA->getMorphClass(),
        'owner_id' => null,
        'name' => 'CORRUPT',
        'price' => 1000,
    ]))->toThrow(InvalidArgumentException::class);

    app()->instance(OwnerResolverInterface::class, new class implements OwnerResolverInterface
    {
        public function resolve(): ?RecordReference
        {
            return null;
        }
    });

    expect(fn () => Product::query()->forOwner()->pluck('id')->all())
        ->toThrow(RuntimeException::class);

    $ids = OwnerContext::withOwner(null, static function (): array {
        return Product::query()->forOwner()->pluck('id')->all();
    });

    expect($ids)
        ->toContain($productGlobal->id)
        ->not->toContain($productA->id);
});

it('auto-assigns owner on create when enabled', function (): void {
    $ownerA = TestOwner::query()->create(['name' => 'Owner A']);

    app()->instance(OwnerResolverInterface::class, new class($ownerA) implements OwnerResolverInterface
    {
        public function __construct(
            private readonly ?Model $owner,
        ) {}

        public function resolve(): ?RecordReference
        {
            return EloquentRecordReference::fromModel($this->owner);
        }
    });

    $product = Product::query()->create([
        'name' => 'Auto Assigned',
        'price' => 1000,
    ]);

    expect($product->owner_type)->toBe($ownerA->getMorphClass())
        ->and($product->owner_id)->toBe($ownerA->getKey());
});

it('blocks cross-tenant updates to an already-loaded product', function (): void {
    config()->set('products.features.owner.auto_assign_on_create', false);

    $ownerA = TestOwner::query()->create(['name' => 'Owner A']);
    $ownerB = TestOwner::query()->create(['name' => 'Owner B']);

    $product = OwnerContext::withOwner($ownerA, static function () use ($ownerA): Product {
        return Product::query()->create([
            'owner_type' => $ownerA->getMorphClass(),
            'owner_id' => $ownerA->getKey(),
            'name' => 'Owned by A',
            'price' => 1000,
        ]);
    });

    app()->instance(OwnerResolverInterface::class, new class($ownerB) implements OwnerResolverInterface
    {
        public function __construct(
            private readonly ?Model $owner,
        ) {}

        public function resolve(): ?RecordReference
        {
            return EloquentRecordReference::fromModel($this->owner);
        }
    });

    expect(fn () => $product->update(['name' => 'Hacked']))
        ->toThrow(AuthorizationException::class);
});

it('blocks updating global products from an owner context', function (): void {
    config()->set('products.features.owner.auto_assign_on_create', false);
    config()->set('products.features.owner.include_global', true);

    $ownerA = TestOwner::query()->create(['name' => 'Owner A']);

    $productGlobal = OwnerContext::withOwner(null, static function (): Product {
        return Product::query()->create([
            'owner_type' => null,
            'owner_id' => null,
            'name' => 'Global',
            'price' => 1000,
        ]);
    });

    app()->instance(OwnerResolverInterface::class, new class($ownerA) implements OwnerResolverInterface
    {
        public function __construct(
            private readonly ?Model $owner,
        ) {}

        public function resolve(): ?RecordReference
        {
            return EloquentRecordReference::fromModel($this->owner);
        }
    });

    expect(fn () => $productGlobal->update(['name' => 'Tenant modified']))
        ->toThrow(AuthorizationException::class);
});

it('scopes Category->products to the category owner plus global', function (): void {
    config()->set('products.features.owner.auto_assign_on_create', false);

    $ownerA = TestOwner::query()->create(['name' => 'Owner A']);
    $ownerB = TestOwner::query()->create(['name' => 'Owner B']);

    $category = OwnerContext::withOwner($ownerA, static function () use ($ownerA): Category {
        return Category::query()->create([
            'owner_type' => $ownerA->getMorphClass(),
            'owner_id' => $ownerA->getKey(),
            'name' => 'A Category',
        ]);
    });

    $productA = OwnerContext::withOwner($ownerA, static function () use ($ownerA): Product {
        return Product::query()->create([
            'owner_type' => $ownerA->getMorphClass(),
            'owner_id' => $ownerA->getKey(),
            'name' => 'A',
            'price' => 1000,
        ]);
    });

    $productB = OwnerContext::withOwner($ownerB, static function () use ($ownerB): Product {
        return Product::query()->create([
            'owner_type' => $ownerB->getMorphClass(),
            'owner_id' => $ownerB->getKey(),
            'name' => 'B',
            'price' => 1000,
        ]);
    });

    $productGlobal = OwnerContext::withOwner(null, static function (): Product {
        return Product::query()->create([
            'owner_type' => null,
            'owner_id' => null,
            'name' => 'G',
            'price' => 1000,
        ]);
    });

    $category->products()->attach([$productA->id, $productB->id, $productGlobal->id]);

    $ids = $category->products()->pluck('products.id')->all();

    expect($ids)
        ->toContain($productA->id)
        ->toContain($productGlobal->id)
        ->not->toContain($productB->id);
});

it('counts Category::withCount(products) using owner-correlated scoping', function (): void {
    config()->set('products.features.owner.auto_assign_on_create', false);

    $ownerA = TestOwner::query()->create(['name' => 'Owner A']);
    $ownerB = TestOwner::query()->create(['name' => 'Owner B']);

    $category = OwnerContext::withOwner($ownerA, static function () use ($ownerA): Category {
        return Category::query()->create([
            'owner_type' => $ownerA->getMorphClass(),
            'owner_id' => $ownerA->getKey(),
            'name' => 'A Category',
        ]);
    });

    $productA = OwnerContext::withOwner($ownerA, static function () use ($ownerA): Product {
        return Product::query()->create([
            'owner_type' => $ownerA->getMorphClass(),
            'owner_id' => $ownerA->getKey(),
            'name' => 'A',
            'price' => 1000,
        ]);
    });

    $productB = OwnerContext::withOwner($ownerB, static function () use ($ownerB): Product {
        return Product::query()->create([
            'owner_type' => $ownerB->getMorphClass(),
            'owner_id' => $ownerB->getKey(),
            'name' => 'B',
            'price' => 1000,
        ]);
    });

    $productGlobal = OwnerContext::withOwner(null, static function (): Product {
        return Product::query()->create([
            'owner_type' => null,
            'owner_id' => null,
            'name' => 'G',
            'price' => 1000,
        ]);
    });

    $category->products()->attach([$productA->id, $productB->id, $productGlobal->id]);

    app()->instance(OwnerResolverInterface::class, new class($ownerA) implements OwnerResolverInterface
    {
        public function __construct(
            private readonly ?Model $owner,
        ) {}

        public function resolve(): ?RecordReference
        {
            return EloquentRecordReference::fromModel($this->owner);
        }
    });

    $categoryWithCount = Category::query()
        ->whereKey($category->id)
        ->withCount('products')
        ->firstOrFail();

    expect($categoryWithCount->products_count)->toBe(2);
});

it('scopes Collection->products to the collection owner plus global', function (): void {
    config()->set('products.features.owner.auto_assign_on_create', false);

    $ownerA = TestOwner::query()->create(['name' => 'Owner A']);
    $ownerB = TestOwner::query()->create(['name' => 'Owner B']);

    $collection = OwnerContext::withOwner($ownerA, static function () use ($ownerA): Collection {
        return Collection::query()->create([
            'owner_type' => $ownerA->getMorphClass(),
            'owner_id' => $ownerA->getKey(),
            'name' => 'A Collection',
            'type' => 'manual',
        ]);
    });

    $productA = OwnerContext::withOwner($ownerA, static function () use ($ownerA): Product {
        return Product::query()->create([
            'owner_type' => $ownerA->getMorphClass(),
            'owner_id' => $ownerA->getKey(),
            'name' => 'A',
            'price' => 1000,
        ]);
    });

    $productB = OwnerContext::withOwner($ownerB, static function () use ($ownerB): Product {
        return Product::query()->create([
            'owner_type' => $ownerB->getMorphClass(),
            'owner_id' => $ownerB->getKey(),
            'name' => 'B',
            'price' => 1000,
        ]);
    });

    $productGlobal = OwnerContext::withOwner(null, static function (): Product {
        return Product::query()->create([
            'owner_type' => null,
            'owner_id' => null,
            'name' => 'G',
            'price' => 1000,
        ]);
    });

    $collection->products()->attach([$productA->id, $productB->id, $productGlobal->id]);

    $ids = $collection->products()->pluck('products.id')->all();

    expect($ids)
        ->toContain($productA->id)
        ->toContain($productGlobal->id)
        ->not->toContain($productB->id);
});

it('auto-assigns owner on create for other owner-aware product models', function (): void {
    $ownerA = TestOwner::query()->create(['name' => 'Owner A']);

    app()->instance(OwnerResolverInterface::class, new class($ownerA) implements OwnerResolverInterface
    {
        public function __construct(
            private readonly ?Model $owner,
        ) {}

        public function resolve(): ?RecordReference
        {
            return EloquentRecordReference::fromModel($this->owner);
        }
    });

    $category = Category::query()->create(['name' => 'Auto Category']);
    $collection = Collection::query()->create(['name' => 'Auto Collection']);
    $attribute = Attribute::query()->create(['code' => 'color', 'name' => 'Color']);

    expect($category->owner_type)->toBe($ownerA->getMorphClass())
        ->and($category->owner_id)->toBe($ownerA->getKey())
        ->and($collection->owner_type)->toBe($ownerA->getMorphClass())
        ->and($collection->owner_id)->toBe($ownerA->getKey())
        ->and($attribute->owner_type)->toBe($ownerA->getMorphClass())
        ->and($attribute->owner_id)->toBe($ownerA->getKey());
});

it('updates tenant variants without reading a nonexistent slug under strict attribute access', function (): void {
    $owner = TestOwner::query()->create(['name' => 'Strict Variant Owner']);

    OwnerContext::withOwner($owner, function (): void {
        $product = Product::query()->create(['name' => 'Strict Variant Product', 'price' => 1000]);
        $variant = Variant::query()->create([
            'product_id' => $product->id,
            'name' => 'Original Variant',
            'sku' => 'STRICT-VARIANT',
        ])->refresh();

        $previous = Model::preventsAccessingMissingAttributes();
        Model::preventAccessingMissingAttributes();

        try {
            expect($variant->update(['name' => 'Updated Variant']))->toBeTrue()
                ->and($variant->refresh()->name)->toBe('Updated Variant');
        } finally {
            Model::preventAccessingMissingAttributes($previous);
        }
    });
});
