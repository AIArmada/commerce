<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\TestCase;
use AIArmada\FilamentTax\Resources\TaxZoneResource;
use AIArmada\FilamentTax\Resources\TaxZoneResource\RelationManagers\RatesRelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;

uses(TestCase::class);

it('exposes the tax zone administration surface', function (): void {
    $schema = TaxZoneResource::form(Schema::make());
    $table = TaxZoneResource::table(Table::make(Mockery::mock(HasTable::class)));

    expect($schema->getComponents())->not->toBeEmpty()
        ->and(array_keys($table->getColumns()))->toContain('name', 'jurisdiction_level', 'is_additive', 'country.name', 'state.name', 'rates_count')
        ->and(TaxZoneResource::getPages())->toHaveKeys(['index', 'create', 'view', 'edit'])
        ->and(TaxZoneResource::getRelations())->toBe([RatesRelationManager::class]);
});
