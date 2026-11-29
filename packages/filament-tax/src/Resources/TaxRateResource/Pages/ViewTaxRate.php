<?php

declare(strict_types=1);

namespace AIArmada\FilamentTax\Resources\TaxRateResource\Pages;

use AIArmada\FilamentTax\Resources\TaxRateResource;
use AIArmada\FilamentTax\Support\FilamentTaxAuthz;
use AIArmada\Tax\Actions\DeleteTaxRatesAction;
use Filament\Actions;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Database\Eloquent\Model;

class ViewTaxRate extends ViewRecord
{
    protected static string $resource = TaxRateResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\EditAction::make()
                ->record($this->getRecord())
                ->authorize(fn (?Model $record = null): bool => FilamentTaxAuthz::recordOrPermission('update', $record, 'tax.rates.update')),
            Actions\DeleteAction::make()
                ->record($this->getRecord())
                ->authorize(fn (?Model $record = null): bool => FilamentTaxAuthz::recordOrPermission('delete', $record, 'tax.rates.delete'))
                ->using(function (Model $record): bool {
                    app(DeleteTaxRatesAction::class)->execute([$record->getKey()]);

                    return true;
                }),
        ];
    }
}
