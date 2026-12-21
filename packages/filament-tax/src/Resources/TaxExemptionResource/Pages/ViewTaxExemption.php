<?php

declare(strict_types=1);

namespace AIArmada\FilamentTax\Resources\TaxExemptionResource\Pages;

use AIArmada\CommerceSupport\Authorization\PermissionKey;
use AIArmada\FilamentTax\Resources\TaxExemptionResource;
use AIArmada\FilamentTax\Support\FilamentTaxAuthz;
use AIArmada\Tax\Actions\Exemption\DeleteTaxExemptionsAction;
use AIArmada\Tax\Models\TaxExemption;
use Filament\Actions;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Database\Eloquent\Model;

class ViewTaxExemption extends ViewRecord
{
    protected static string $resource = TaxExemptionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\EditAction::make()
                ->record($this->getRecord())
                ->authorize(fn (?Model $record = null): bool => FilamentTaxAuthz::recordOrPermission('update', $record, PermissionKey::forModel(TaxExemption::class, 'update'))),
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
