<?php

declare(strict_types=1);

namespace AIArmada\FilamentTax\Resources\TaxClassResource\Pages;

use AIArmada\CommerceSupport\Authorization\PermissionKey;
use AIArmada\FilamentTax\Resources\TaxClassResource;
use AIArmada\FilamentTax\Support\FilamentTaxAuthz;
use AIArmada\Tax\Actions\DeleteTaxClassesAction;
use AIArmada\Tax\Actions\SaveTaxClassAction;
use AIArmada\Tax\Models\TaxClass;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditTaxClass extends EditRecord
{
    protected static string $resource = TaxClassResource::class;

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return app(SaveTaxClassAction::class)->execute($data, $record->getKey());
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\DeleteAction::make()
                ->record($this->getRecord())
                ->authorize(fn (?Model $record = null): bool => FilamentTaxAuthz::recordOrPermission('delete', $record, PermissionKey::forModel(TaxClass::class, 'delete')))
                ->using(function (Model $record): bool {
                    app(DeleteTaxClassesAction::class)->execute([$record->getKey()]);

                    return true;
                }),
        ];
    }
}
