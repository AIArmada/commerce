<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\TestCase;
use AIArmada\FilamentTax\Resources\TaxClassResource;
use Filament\Schemas\Schema;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;

uses(TestCase::class);

it('exposes the tax class administration surface', function (): void {
    $schema = TaxClassResource::form(Schema::make());
    $table = TaxClassResource::table(Table::make(Mockery::mock(HasTable::class)));

    expect($schema->getComponents())->not->toBeEmpty()
        ->and(array_keys($table->getColumns()))->toContain('name', 'slug', 'is_default', 'is_active')
        ->and(TaxClassResource::getPages())->toHaveKeys(['index', 'create', 'edit']);
});
