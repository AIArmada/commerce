<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentProducts\Fixtures\TestOwner;
use AIArmada\Commerce\Tests\FilamentTestCase;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Support\EloquentRecordReference;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\FilamentProducts\Resources\AttributeGroupResource;
use AIArmada\FilamentProducts\Resources\AttributeResource;
use AIArmada\FilamentProducts\Resources\AttributeSetResource;
use AIArmada\FilamentProducts\Resources\CategoryResource;
use AIArmada\FilamentProducts\Resources\CollectionResource;
use AIArmada\FilamentProducts\Resources\ProductResource;
use AIArmada\FilamentProducts\Resources\ProductResource\Tables\ProductsTable;
use AIArmada\FilamentProducts\Widgets\TopSellingProductsWidget;
use AIArmada\Products\Actions\UpdateProductStatus;
use AIArmada\Products\Enums\ProductStatus;
use AIArmada\Products\Models\Product;
use AIArmada\Products\Models\Variant;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;

uses(FilamentTestCase::class);

beforeEach(function (): void {
    Schema::dropIfExists('test_owners');

    Schema::create('test_owners', function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->string('name');
        $table->timestamps();
    });

    config()->set('products.owner.enabled', true);
    config()->set('products.owner.include_global', false);
    config()->set('products.owner.auto_assign_on_create', true);
});

it('denies catalog resource access without granted abilities', function (): void {
    $product = new Product;

    foreach ([
        CategoryResource::class,
        CollectionResource::class,
        AttributeResource::class,
        AttributeGroupResource::class,
        AttributeSetResource::class,
    ] as $resource) {
        expect($resource::canViewAny())->toBeFalse()
            ->and($resource::canView($product))->toBeFalse()
            ->and($resource::canCreate())->toBeFalse()
            ->and($resource::canEdit($product))->toBeFalse()
            ->and($resource::canDelete($product))->toBeFalse()
            ->and($resource::shouldRegisterNavigation())->toBeFalse();
    }
});

it('grants catalog resource access through abilities', function (): void {
    Gate::define('category.viewAny', static fn (): bool => true);

    $user = User::factory()->create();
    $this->be($user);

    expect(CategoryResource::canViewAny())->toBeTrue()
        ->and(CategoryResource::shouldRegisterNavigation())->toBeTrue()
        ->and(CollectionResource::canViewAny())->toBeFalse();
});

it('eager loads product counts instead of querying per row', function (): void {
    $owner = TestOwner::query()->create(['name' => 'Owner']);

    app()->instance(OwnerResolverInterface::class, new class($owner) implements OwnerResolverInterface
    {
        public function __construct(private readonly ?Model $owner) {}

        public function resolve(): ?RecordReference
        {
            return EloquentRecordReference::fromModel($this->owner);
        }
    });

    OwnerContext::withOwner($owner, static function (): void {
        $product = Product::query()->create([
            'name' => 'Counted',
            'slug' => 'counted',
            'price' => 1000,
            'status' => ProductStatus::Active,
        ]);

        Variant::query()->create([
            'product_id' => $product->id,
            'sku' => 'COUNTED-1',
        ]);
    });

    $records = OwnerContext::withOwner($owner, static fn () => ProductResource::getEloquentQuery()->get());

    expect($records)->toHaveCount(1)
        ->and($records[0]->getAttribute('variants_count'))->toBe(1)
        ->and($records[0]->getAttribute('prices_count'))->not->toBeNull()
        ->and($records[0]->getAttribute('active_prices_count'))->not->toBeNull();

    DB::enableQueryLog();

    foreach ($records as $record) {
        $record->getAttribute('variants_count');
        $record->getAttribute('prices_count');
        $record->getAttribute('active_prices_count');
    }

    expect(DB::getQueryLog())->toBe([]);

    DB::disableQueryLog();
});

it('eager loads variant counts for the recent products widget', function (): void {
    $owner = TestOwner::query()->create(['name' => 'Owner']);

    app()->instance(OwnerResolverInterface::class, new class($owner) implements OwnerResolverInterface
    {
        public function __construct(private readonly ?Model $owner) {}

        public function resolve(): ?RecordReference
        {
            return EloquentRecordReference::fromModel($this->owner);
        }
    });

    OwnerContext::withOwner($owner, static function (): void {
        $product = Product::query()->create([
            'name' => 'Widget Counted',
            'slug' => 'widget-counted',
            'price' => 1000,
            'status' => ProductStatus::Active,
        ]);

        Variant::query()->create([
            'product_id' => $product->id,
            'sku' => 'WIDGET-COUNTED-1',
        ]);
    });

    $widget = app(TopSellingProductsWidget::class);
    $method = new ReflectionMethod(TopSellingProductsWidget::class, 'getRecentProductsQuery');

    $records = OwnerContext::withOwner($owner, static fn () => $method->invoke($widget)->get());

    expect($records[0]->getAttribute('variants_count'))->toBe(1);
});

it('uses the canonical catalog schema in the shared integration harness', function (): void {
    expect(Schema::hasColumn('product_variants', 'combination_key'))->toBeTrue()
        ->and(Schema::hasColumn('product_variants', 'stock_quantity'))->toBeFalse()
        ->and(Schema::hasIndex('products', 'products_slug_owner_unique'))->toBeTrue()
        ->and(Schema::hasIndex('products', 'products_slug_global_unique'))->toBeTrue()
        ->and(Schema::hasIndex('product_variants', 'product_variants_combination_key_owner_unique'))->toBeTrue()
        ->and(Schema::hasIndex('product_attribute_sets', 'product_attribute_sets_default_global_unique'))->toBeTrue()
        ->and(Schema::hasIndex('product_attribute_values', 'product_attribute_values_identity_default_locale_unique'))->toBeTrue();
});

it('updates selected owner products via bulk status actions while resolving UpdateProductStatus once', function (string $actionName, ProductStatus $initialStatus, ProductStatus $expectedStatus): void {
    $owner = TestOwner::query()->create(['name' => 'Owner']);

    app()->instance(OwnerResolverInterface::class, new class($owner) implements OwnerResolverInterface
    {
        public function __construct(private readonly ?Model $owner) {}

        public function resolve(): ?RecordReference
        {
            return EloquentRecordReference::fromModel($this->owner);
        }
    });

    $products = OwnerContext::withOwner($owner, static fn (): array => [
        Product::query()->create([
            'name' => 'Bulk First',
            'slug' => 'bulk-first',
            'price' => 1000,
            'status' => $initialStatus,
        ]),
        Product::query()->create([
            'name' => 'Bulk Second',
            'slug' => 'bulk-second',
            'price' => 2000,
            'status' => $initialStatus,
        ]),
    ]);

    $resolutions = 0;

    app()->resolving(UpdateProductStatus::class, static function () use (&$resolutions): void {
        $resolutions++;
    });

    /** @var HasTable $livewire */
    $livewire = Mockery::mock(HasTable::class);
    $table = ProductsTable::configure(Table::make($livewire));
    $action = $table->getBulkAction($actionName);
    $handler = $action?->getActionFunction();

    expect($action)->not->toBeNull()
        ->and($handler)->not->toBeNull();

    OwnerContext::withOwner($owner, static fn () => $action->evaluate($handler, [
        'records' => Collection::make($products),
    ]));

    expect($resolutions)->toBe(1)
        ->and($products[0]->fresh()?->status)->toBe($expectedStatus)
        ->and($products[1]->fresh()?->status)->toBe($expectedStatus);
})->with([
    'activate' => ['activate', ProductStatus::Draft, ProductStatus::Active],
    'draft' => ['draft', ProductStatus::Active, ProductStatus::Draft],
]);
