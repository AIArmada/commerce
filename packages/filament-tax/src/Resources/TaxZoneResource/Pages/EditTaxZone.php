<?php

declare(strict_types=1);

namespace AIArmada\FilamentTax\Resources\TaxZoneResource\Pages;

use AIArmada\CommerceSupport\Authorization\PermissionKey;
use AIArmada\FilamentTax\Resources\TaxZoneResource;
use AIArmada\FilamentTax\Support\FilamentTaxAuthz;
use AIArmada\Tax\Actions\DeleteTaxZonesAction;
use AIArmada\Tax\Actions\SaveTaxZoneAction;
use AIArmada\Tax\Models\TaxZone;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditTaxZone extends EditRecord
{
    protected static string $resource = TaxZoneResource::class;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $record = $this->getRecord();

        if ($record instanceof TaxZone) {
            $data['area_ids'] = $record->areas()->pluck('address_area_id')->all();
        }

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return app(SaveTaxZoneAction::class)->execute($data, $record->getKey());
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\ViewAction::make()
                ->record($this->getRecord())
                ->authorize(fn (?Model $record = null): bool => FilamentTaxAuthz::recordOrPermission('view', $record, PermissionKey::forModel(TaxZone::class, 'view'))),
            Actions\DeleteAction::make()
                ->record($this->getRecord())
                ->authorize(fn (?Model $record = null): bool => FilamentTaxAuthz::recordOrPermission('delete', $record, PermissionKey::forModel(TaxZone::class, 'delete')))
                ->using(function (Model $record): bool {
                    app(DeleteTaxZonesAction::class)->execute([$record->getKey()]);

                    return true;
                }),
        ];
    }
}
