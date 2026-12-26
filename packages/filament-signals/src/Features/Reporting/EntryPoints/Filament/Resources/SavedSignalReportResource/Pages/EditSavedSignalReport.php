<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Resources\SavedSignalReportResource\Pages;

use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Resources\SavedSignalReportResource;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Resources\SavedSignalReportResource\Schemas\SavedSignalReportForm;
use AIArmada\FilamentSignals\Features\Reporting\Support\SavedSignalReportMutationGuard;
use AIArmada\Signals\Features\Reporting\Api\SavedReportAdministration;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class EditSavedSignalReport extends EditRecord
{
    protected static string $resource = SavedSignalReportResource::class;

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        try {
            app(SavedReportAdministration::class)->update((string) $record->getKey(), $data);
        } catch (InvalidArgumentException $exception) {
            $field = str_contains(mb_strtolower($exception->getMessage()), 'filter')
                ? 'filters'
                : SavedSignalReportForm::settingsErrorKey($data['report_type'] ?? null);

            throw ValidationException::withMessages([
                'data.' . $field => $exception->getMessage(),
            ]);
        }

        return $record->refresh();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        $data = app(SavedSignalReportMutationGuard::class)->sanitize($data);

        return $this->clearSettingsWhenReportTypeChanges($data);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function clearSettingsWhenReportTypeChanges(array $data): array
    {
        if (($data['report_type'] ?? null) !== $this->getRecord()->getAttribute('report_type') && ! array_key_exists('settings', $data)) {
            $data['settings'] = null;
        }

        return $data;
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
