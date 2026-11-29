<?php

declare(strict_types=1);

namespace AIArmada\FilamentTax\Resources\TaxClassResource\Pages;

use AIArmada\FilamentTax\Resources\TaxClassResource;
use AIArmada\FilamentTax\Support\FilamentTaxAuthz;
use AIArmada\Tax\Models\TaxClass;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListTaxClasses extends ListRecords
{
    protected static string $resource = TaxClassResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->authorize(fn (): bool => FilamentTaxAuthz::can('create', TaxClass::class)),
        ];
    }
}
