<?php

declare(strict_types=1);

namespace AIArmada\FilamentTax\Resources\TaxExemptionResource\Pages;

use AIArmada\FilamentTax\Resources\TaxExemptionResource;
use AIArmada\FilamentTax\Support\FilamentTaxAuthz;
use AIArmada\Tax\Models\TaxExemption;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListTaxExemptions extends ListRecords
{
    protected static string $resource = TaxExemptionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->authorize(fn (): bool => FilamentTaxAuthz::can('create', TaxExemption::class)),
        ];
    }
}
