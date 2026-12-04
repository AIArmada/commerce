<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\TestCase;
use AIArmada\FilamentTax\Resources\TaxRateResource;
use Filament\Schemas\Schema;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;

uses(TestCase::class);

it('exposes the tax rate administration surface', function (): void {
    $schema = TaxRateResource::form(Schema::make());
    $table = TaxRateResource::table(Table::make(Mockery::mock(HasTable::class)));

    expect($schema->getComponents())->not->toBeEmpty()
        ->and(array_keys($table->getColumns()))->toContain('zone.name', 'name', 'tax_class', 'rate', 'is_compound', 'is_shipping')
        ->and(TaxRateResource::getPages())->toHaveKeys(['index', 'create', 'view', 'edit']);
});
