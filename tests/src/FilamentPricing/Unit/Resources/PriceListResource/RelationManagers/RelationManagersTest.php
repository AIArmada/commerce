<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentTestCase;
use AIArmada\FilamentPricing\Resources\PriceListResource\RelationManagers\PricesRelationManager;
use AIArmada\FilamentPricing\Resources\PriceListResource\RelationManagers\TiersRelationManager;
use AIArmada\Pricing\Models\Price;
use AIArmada\Pricing\Models\PriceTier;
use Filament\Schemas\Schema;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;

uses(FilamentTestCase::class);

it('builds the prices relation manager and eager loads its morph target', function (): void {
    $manager = new PricesRelationManager;
    $table = $manager->table(Table::make(Mockery::mock(HasTable::class)));
    $query = $table->applyQueryScopes(Price::query());

    expect($manager->form(Schema::make())->getComponents())->not->toBeEmpty()
        ->and(collect($table->getColumns())->map(fn ($column) => $column->getName())->all())->toContain('priceable_type', 'amount')
        ->and(array_keys($query->getEagerLoads()))->toContain('priceable');
});

it('builds the tiers relation manager and eager loads its morph target', function (): void {
    $manager = new TiersRelationManager;
    $table = $manager->table(Table::make(Mockery::mock(HasTable::class)));
    $query = $table->applyQueryScopes(PriceTier::query());

    expect($manager->form(Schema::make())->getComponents())->not->toBeEmpty()
        ->and(collect($table->getColumns())->map(fn ($column) => $column->getName())->all())->toContain('quantity_range', 'pricing_type')
        ->and(array_keys($query->getEagerLoads()))->toContain('tierable');
});
