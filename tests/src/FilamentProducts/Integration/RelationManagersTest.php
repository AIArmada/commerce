<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\TestCase;
use AIArmada\FilamentProducts\Resources\ProductResource;
use AIArmada\FilamentProducts\Resources\ProductResource\RelationManagers\OptionsRelationManager;
use AIArmada\FilamentProducts\Resources\ProductResource\RelationManagers\PricesRelationManager;
use AIArmada\FilamentProducts\Resources\ProductResource\RelationManagers\VariantsRelationManager;
use AIArmada\Products\Enums\ProductStatus;
use AIArmada\Products\Enums\ProductType;
use AIArmada\Products\Models\Option;
use AIArmada\Products\Models\Product;
use Filament\Actions\EditAction;
use Filament\Schemas\Schema;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema as SchemaFacade;

uses(TestCase::class);

afterEach(function (): void {
    Mockery::close();
});

it('executes option manage_values action to create/update/delete values', function (): void {
    expect(SchemaFacade::hasColumn((new Option)->getTable(), 'display_name'))->toBeTrue();

    $product = Product::query()->create([
        'name' => 'P',
        'slug' => 'p',
        'currency' => 'MYR',
        'price' => 1000,
        'status' => ProductStatus::Active,
        'supports_variants' => true,
    ]);

    /** @var Option $option */
    $option = $product->options()->create([
        'name' => 'Color',
        'display_name' => 'Color',
        'position' => 0,
        'visibility' => 'visible',
    ]);

    $existing = $option->values()->create([
        'name' => 'Red',
        'position' => 0,
    ]);

    $manager = app(OptionsRelationManager::class);
    invade($manager)->ownerRecord = $product;
    Gate::shouldReceive('authorize')->once()->with('update', $product)->andReturn(Response::allow());

    expect($manager->form(Schema::make()))->toBeInstanceOf(Schema::class);

    /** @var HasTable $livewire */
    $livewire = Mockery::mock(HasTable::class);
    $table = $manager->table(Table::make($livewire));

    $action = $table->getAction('manage_values');
    $handler = $action?->record($option)->getActionFunction();

    expect($handler)->not->toBeNull();

    $handler($option, [
        'option_values' => [
            ['id' => $existing->id, 'name' => 'Red Updated', 'position' => 1],
            ['name' => 'Blue', 'position' => 2],
        ],
    ]);

    $option->refresh();

    expect($option->values()->count())->toBe(2);
    expect($option->values()->pluck('name')->all())
        ->toContain('Red Updated', 'Blue');
});

it('exercises variant relation manager actions and bulk actions', function (): void {
    $product = Product::query()->create([
        'name' => 'P',
        'slug' => 'p2',
        'currency' => 'MYR',
        'price' => 1000,
        'status' => ProductStatus::Active,
        'supports_variants' => true,
    ]);

    $variant = $product->variants()->create([
        'sku' => 'SKU-1',
        'price' => 1000,
        'is_default' => false,
    ]);

    $manager = app(VariantsRelationManager::class);
    invade($manager)->ownerRecord = $product;

    expect($manager->form(Schema::make()))->toBeInstanceOf(Schema::class);

    /** @var HasTable $livewire */
    $livewire = Mockery::mock(HasTable::class);
    $table = $manager->table(Table::make($livewire));

    /** @var EditAction $edit */
    $edit = $table->getAction('edit');

    expect($edit)->not->toBeNull();

    $recordMutator = (function () use ($edit) {
        $property = new ReflectionProperty($edit::class, 'mutateRecordDataUsing');

        return $property->getValue($edit);
    })();

    expect($recordMutator)->not->toBeNull();

    expect($recordMutator(['price' => 1000]))->toBe(['price' => '10.00']);

    $edit->mutateFormDataUsing(fn (array $data): array => $data);
    $edit->data(['price' => 10.0]);

    // Re-run the configured mutator from the relation manager.
    $edit = $manager->table(Table::make($livewire))->getAction('edit');
    $edit->data(['price' => 10.0]);

    expect($edit->getData()['price'])->toBe(1000);
});

it('shows relation managers only for variant-capable products', function (): void {
    $simpleProduct = Product::query()->create([
        'name' => 'Simple Product',
        'slug' => 'simple-product',
        'currency' => 'MYR',
        'price' => 1000,
        'status' => ProductStatus::Active,
        'supports_variants' => false,
    ]);

    $digitalTicket = Product::query()->create([
        'name' => 'Digital Ticket',
        'slug' => 'digital-ticket',
        'currency' => 'MYR',
        'price' => 1000,
        'status' => ProductStatus::Active,
        'type' => ProductType::Digital,
        'supports_variants' => true,
        'tracks_inventory' => true,
    ]);

    expect(VariantsRelationManager::canViewForRecord($simpleProduct, ProductResource::class))->toBeFalse()
        ->and(OptionsRelationManager::canViewForRecord($simpleProduct, ProductResource::class))->toBeFalse()
        ->and(VariantsRelationManager::canViewForRecord($digitalTicket, ProductResource::class))->toBeTrue()
        ->and(OptionsRelationManager::canViewForRecord($digitalTicket, ProductResource::class))->toBeTrue();
});

it('keeps the computed active price column unsortable', function (): void {
    $product = Product::query()->create([
        'name' => 'Price Sort Product',
        'slug' => 'price-sort-product',
        'currency' => 'MYR',
        'price' => 1000,
        'status' => ProductStatus::Active,
    ]);

    $manager = app(PricesRelationManager::class);
    invade($manager)->ownerRecord = $product;

    /** @var HasTable $livewire */
    $livewire = Mockery::mock(HasTable::class);
    $table = $manager->table(Table::make($livewire));

    expect($table->getColumn('is_active')->isSortable())->toBeFalse();
});
