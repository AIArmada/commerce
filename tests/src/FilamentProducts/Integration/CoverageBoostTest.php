<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentTestCase;
use AIArmada\FilamentProducts\FilamentProductsPlugin;
use AIArmada\FilamentProducts\Resources\AttributeGroupResource;
use AIArmada\FilamentProducts\Resources\AttributeResource;
use AIArmada\FilamentProducts\Resources\AttributeSetResource;
use AIArmada\FilamentProducts\Resources\CategoryResource;
use AIArmada\FilamentProducts\Resources\CollectionResource;
use AIArmada\FilamentProducts\Resources\ProductResource;
use Filament\Panel;
use Filament\Schemas\Schema;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;

uses(FilamentTestCase::class);

afterEach(function (): void {
    Mockery::close();
});

function makeFilamentProductsTable(): Table
{
    /** @var HasTable $livewire */
    $livewire = Mockery::mock(HasTable::class);

    return Table::make($livewire);
}

it('builds resource schemas and tables', function (): void {
    foreach ([
        ProductResource::class,
        CategoryResource::class,
        CollectionResource::class,
        AttributeResource::class,
        AttributeGroupResource::class,
        AttributeSetResource::class,
    ] as $resource) {
        expect($resource::form(Schema::make()))->toBeInstanceOf(Schema::class);
        expect($resource::table(makeFilamentProductsTable()))->toBeInstanceOf(Table::class);
    }
});

it('registers the filament products plugin', function (): void {
    $panel = Panel::make()->id('admin');

    $plugin = FilamentProductsPlugin::make();

    expect($plugin->getId())->toBe('filament-products');

    $plugin->register($panel);
    $plugin->boot($panel);
});
