<?php

declare(strict_types=1);

namespace AIArmada\FilamentAddressing\Resources\AddressAreaResource\Pages;

use AIArmada\Addressing\Contracts\AddressAreaWriter;
use AIArmada\Addressing\Features\Geography\Api\GeographyAdminApi;
use AIArmada\FilamentAddressing\Persistence\AddressingFilterOptions;
use AIArmada\FilamentAddressing\Resources\AddressAreaResource;
use AIArmada\FilamentAddressing\Schemas\AddressAreaFormSchema;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use LogicException;

final class EditAddressArea extends EditRecord
{
    protected static string $resource = AddressAreaResource::class;

    public static function canAccess(array $parameters = []): bool
    {
        return ! AddressAreaResource::isReadOnly() && parent::canAccess($parameters);
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\DeleteAction::make()
                ->visible(fn (Model $record): bool => $record->getAttribute('source') === 'manual')
                ->authorize(fn (Model $record): bool => $record->getAttribute('source') === 'manual'
                    && AddressAreaResource::canDelete($record))
                ->modalDescription(function (Model $record): string {
                    $childCount = app(GeographyAdminApi::class)->childAreaCount((string) $record->getKey());

                    if ($childCount > 0) {
                        return "This area has {$childCount} child area(s). Deleting will orphan them (their parent will be set to null). Are you sure?";
                    }

                    return 'Are you sure you\'d like to delete this area?';
                })
                ->after(function (): void {
                    AddressingFilterOptions::forgetAreaOptions();
                }),
        ];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        if (($data['hierarchy_type'] ?? null) === null && $this->record instanceof Model) {
            $countryId = $data['country_id'] ?? $this->record->getAttribute('country_id');
            $resolved = AddressAreaFormSchema::defaultHierarchyType(
                (string) $this->record->getKey(),
                is_string($countryId) ? $countryId : null,
            );

            if ($resolved !== null) {
                $data['hierarchy_type'] = $resolved;
            }
        }

        return $data;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $api = app(GeographyAdminApi::class);

        if ($this->record instanceof Model && $this->record->getAttribute('source') !== 'manual') {
            unset($data['hierarchy_type']);
        } elseif ($this->record instanceof Model && array_key_exists('hierarchy_type', $data)) {
            $currentHierarchyType = $api->containedHierarchyType(
                (string) $this->record->getKey(),
                (string) $this->record->getAttribute('source'),
            );

            if ($currentHierarchyType === $data['hierarchy_type']) {
                unset($data['hierarchy_type']);
            }
        }

        if (isset($data['parent_id']) && $this->record instanceof Model) {
            $parentId = (string) $data['parent_id'];
            $message = $api->validateParentAssignment((string) $this->record->getKey(), $parentId);

            if ($message !== null) {
                throw ValidationException::withMessages([
                    'parent_id' => $message,
                ]);
            }

            $childLevel = array_key_exists('level', $data) && $data['level'] !== null && $data['level'] !== ''
                ? (int) $data['level']
                : $api->areaLevel((string) $this->record->getKey());

            $levelMessage = $api->validateParentCompatibility($api->areaLevel($parentId), $childLevel);

            if ($levelMessage !== null) {
                throw ValidationException::withMessages([
                    'parent_id' => $levelMessage,
                ]);
            }
        }

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        if (! is_a($record, app(GeographyAdminApi::class)->areaModelClass())) {
            throw new LogicException('Expected an address area record.');
        }

        if ($record->getAttribute('source') !== 'manual') {
            $data = array_intersect_key($data, ['is_active' => true]);
        } else {
            unset($data['source'], $data['source_id'], $data['parent_source_id']);
        }

        $id = app(AddressAreaWriter::class)->handle($data, (string) $record->getKey(), $record::class);

        AddressingFilterOptions::forgetAreaOptions();

        return $record->newQuery()->with(['country', 'parent'])->findOrFail($id);
    }
}
