<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentTestCase;
use AIArmada\FilamentTax\Resources\TaxClassResource;
use AIArmada\FilamentTax\Resources\TaxRateResource;
use AIArmada\FilamentTax\Resources\TaxZoneResource;
use AIArmada\FilamentTax\Resources\TaxZoneResource\RelationManagers\RatesRelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;

uses(FilamentTestCase::class);

it('exposes the tax administration resource surface', function (string $resource, array $columns, array $pages): void {
    $schema = $resource::form(Schema::make());
    $table = $resource::table(Table::make(Mockery::mock(HasTable::class)));

    expect($schema->getComponents())->not->toBeEmpty()
        ->and(array_keys($table->getColumns()))->toContain(...$columns)
        ->and($resource::getPages())->toHaveKeys($pages);
})->with([
    'class' => [TaxClassResource::class, ['name', 'slug', 'is_default', 'is_active'], ['index', 'create', 'edit']],
    'rate' => [TaxRateResource::class, ['zone.name', 'name', 'tax_class', 'rate', 'is_compound', 'is_shipping'], ['index', 'create', 'view', 'edit']],
    'zone' => [TaxZoneResource::class, ['name', 'jurisdiction_level', 'is_additive', 'country.name', 'state.name', 'rates_count'], ['index', 'create', 'view', 'edit']],
]);

it('exposes tax zone rates through its relation manager', function (): void {
    expect(TaxZoneResource::getRelations())->toBe([RatesRelationManager::class]);
});
