<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\TestCase;
use AIArmada\FilamentPricing\Resources\PriceListResource\RelationManagers\PricesRelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;

uses(TestCase::class);

it('builds prices relation manager form and table', function (): void {
    $manager = new PricesRelationManager;

    expect($manager->form(Schema::make())->getComponents())->not->toBeEmpty();

    $livewire = Mockery::mock(HasTable::class);

    $table = $manager->table(Table::make($livewire));

    $columnNames = collect($table->getColumns())
        ->map(fn ($column) => $column->getName())
        ->all();

    expect($columnNames)->toContain('priceable_type');
    expect($columnNames)->toContain('amount');
});
