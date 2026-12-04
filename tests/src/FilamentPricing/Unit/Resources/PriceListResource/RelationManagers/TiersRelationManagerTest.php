<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\TestCase;
use AIArmada\FilamentPricing\Resources\PriceListResource\RelationManagers\TiersRelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;

uses(TestCase::class);

it('builds tiers relation manager form and table', function (): void {
    $manager = new TiersRelationManager;

    expect($manager->form(Schema::make())->getComponents())->not->toBeEmpty();

    $livewire = Mockery::mock(HasTable::class);

    $table = $manager->table(Table::make($livewire));

    $columnNames = collect($table->getColumns())
        ->map(fn ($column) => $column->getName())
        ->all();

    expect($columnNames)->toContain('quantity_range');
    expect($columnNames)->toContain('pricing_type');
});
