<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentTestCase;
use AIArmada\FilamentPricing\Resources\PriceListResource;
use AIArmada\FilamentPricing\Resources\PriceListResource\RelationManagers\PricesRelationManager;
use AIArmada\FilamentPricing\Resources\PriceListResource\RelationManagers\TiersRelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;

uses(FilamentTestCase::class);

it('exposes the price list administration surface', function (): void {
    $schema = PriceListResource::form(Schema::make());
    $table = PriceListResource::table(Table::make(Mockery::mock(HasTable::class)));

    expect($schema->getComponents())->not->toBeEmpty()
        ->and(array_keys($table->getColumns()))->toContain('name', 'currency', 'prices_count', 'priority', 'is_default', 'deactivated_at', 'starts_at', 'ends_at')
        ->and(PriceListResource::getPages())->toHaveKeys(['index', 'create', 'view', 'edit'])
        ->and(PriceListResource::getRelations())->toContain(PricesRelationManager::class, TiersRelationManager::class);
});
