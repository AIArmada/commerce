<?php

declare(strict_types=1);

namespace AIArmada\FilamentTax\Resources\TaxZoneResource\Pages;

use AIArmada\FilamentTax\Resources\TaxZoneResource;
use AIArmada\FilamentTax\Support\FilamentTaxAuthz;
use AIArmada\Tax\Actions\DeleteTaxZonesAction;
use AIArmada\Tax\Actions\SaveTaxZoneAction;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditTaxZone extends EditRecord
{
    protected static string $resource = TaxZoneResource::class;

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return app(SaveTaxZoneAction::class)->execute($data, $record->getKey());
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\ViewAction::make()
                ->record($this->getRecord())
                ->authorize(fn (?Model $record = null): bool => FilamentTaxAuthz::recordOrPermission('view', $record, 'tax.zones.view')),
            Actions\DeleteAction::make()
                ->record($this->getRecord())
                ->authorize(fn (?Model $record = null): bool => FilamentTaxAuthz::recordOrPermission('delete', $record, 'tax.zones.delete'))
                ->using(function (Model $record): bool {
                    app(DeleteTaxZonesAction::class)->execute([$record->getKey()]);

                    return true;
                }),
        ];
    }
}
