<?php

declare(strict_types=1);

namespace AIArmada\FilamentTax\Resources\TaxExemptionResource\Pages;

use AIArmada\CommerceSupport\Authorization\PermissionKey;
use AIArmada\FilamentTax\Actions\ValidateExemptableEntityAction;
use AIArmada\FilamentTax\Resources\TaxExemptionResource;
use AIArmada\FilamentTax\Support\FilamentTaxAuthz;
use AIArmada\Tax\Actions\Exemption\DeleteTaxExemptionsAction;
use AIArmada\Tax\Actions\Exemption\UpdateTaxExemptionAction;
use AIArmada\Tax\Models\TaxExemption;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditTaxExemption extends EditRecord
{
    protected static string $resource = TaxExemptionResource::class;

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $data = app(ValidateExemptableEntityAction::class)->execute($data);

        return app(UpdateTaxExemptionAction::class)->execute($record->getKey(), $data);
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\ViewAction::make()
                ->record($this->getRecord())
                ->authorize(fn (?Model $record = null): bool => FilamentTaxAuthz::recordOrPermission('view', $record, PermissionKey::forModel(TaxExemption::class, 'view'))),
            Actions\DeleteAction::make()
                ->record($this->getRecord())
                ->authorize(fn (?Model $record = null): bool => FilamentTaxAuthz::recordOrPermission('delete', $record, PermissionKey::forModel(TaxExemption::class, 'delete')))
                ->using(function (Model $record): bool {
                    app(DeleteTaxExemptionsAction::class)->execute([$record->getKey()]);

                    return true;
                }),
        ];
    }
}
