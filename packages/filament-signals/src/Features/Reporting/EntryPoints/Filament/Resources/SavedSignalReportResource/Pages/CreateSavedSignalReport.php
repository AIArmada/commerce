<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Resources\SavedSignalReportResource\Pages;

use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\ReportPage;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Resources\SavedSignalReportResource;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Resources\SavedSignalReportResource\Schemas\SavedSignalReportForm;
use AIArmada\FilamentSignals\Features\Reporting\Support\SavedSignalReportMutationGuard;
use AIArmada\Signals\Features\Reporting\Api\SavedReportAdministration;
use AIArmada\Signals\Features\Reporting\Models\SavedSignalReport;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class CreateSavedSignalReport extends CreateRecord
{
    protected static string $resource = SavedSignalReportResource::class;

    public function getTitle(): string
    {
        return ($this->data['report_type'] ?? null) === 'conversion_funnel' ? 'New funnel' : 'New saved report';
    }

    protected function handleRecordCreation(array $data): Model
    {
        try {
            $id = app(SavedReportAdministration::class)->create($data);
        } catch (InvalidArgumentException $exception) {
            $field = str_contains(mb_strtolower($exception->getMessage()), 'filter')
                ? 'filters'
                : SavedSignalReportForm::settingsErrorKey($data['report_type'] ?? null);

            throw ValidationException::withMessages([
                'data.' . $field => $exception->getMessage(),
            ]);
        }

        return SavedSignalReport::query()->findOrFail($id);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return app(SavedSignalReportMutationGuard::class)->sanitize($data);
    }

    protected function getRedirectUrl(): string
    {
        $report = $this->getRecord();

        return ($report instanceof SavedSignalReport ? ReportPage::urlForReport($report) : null)
            ?? $this->getResource()::getUrl('index');
    }
}
