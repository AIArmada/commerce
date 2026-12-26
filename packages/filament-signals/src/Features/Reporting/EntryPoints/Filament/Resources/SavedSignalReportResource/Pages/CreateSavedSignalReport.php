<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Resources\SavedSignalReportResource\Pages;

use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\ReportPage;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Resources\SavedSignalReportResource;
use AIArmada\FilamentSignals\Features\Reporting\Support\SavedSignalReportMutationGuard;
use AIArmada\Signals\Features\Reporting\Api\SavedReportAdministration;
use AIArmada\Signals\Features\Reporting\Models\SavedSignalReport;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

final class CreateSavedSignalReport extends CreateRecord
{
    protected static string $resource = SavedSignalReportResource::class;

    public function getTitle(): string
    {
        return ($this->data['report_type'] ?? null) === 'conversion_funnel' ? 'New funnel' : 'New saved report';
    }

    protected function handleRecordCreation(array $data): Model
    {
        $id = app(SavedReportAdministration::class)->create($data);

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
