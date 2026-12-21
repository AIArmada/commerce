<?php

declare(strict_types=1);

namespace AIArmada\FilamentTax\Resources\TaxRateResource\Pages;

use AIArmada\CommerceSupport\Authorization\PermissionKey;
use AIArmada\FilamentTax\Resources\TaxRateResource;
use AIArmada\FilamentTax\Support\FilamentTaxAuthz;
use AIArmada\Tax\Actions\DeleteTaxRatesAction;
use AIArmada\Tax\Actions\SaveTaxRateAction;
use AIArmada\Tax\Models\TaxRate;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditTaxRate extends EditRecord
{
    protected static string $resource = TaxRateResource::class;

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return app(SaveTaxRateAction::class)->execute($data, $record->getKey());
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\ViewAction::make()
                ->record($this->getRecord())
                ->authorize(fn (?Model $record = null): bool => FilamentTaxAuthz::recordOrPermission('view', $record, PermissionKey::forModel(TaxRate::class, 'view'))),
            Actions\DeleteAction::make()
                ->record($this->getRecord())
                ->authorize(fn (?Model $record = null): bool => FilamentTaxAuthz::recordOrPermission('delete', $record, PermissionKey::forModel(TaxRate::class, 'delete')))
                ->using(function (Model $record): bool {
                    app(DeleteTaxRatesAction::class)->execute([$record->getKey()]);

                    return true;
                }),
        ];
    }
}
