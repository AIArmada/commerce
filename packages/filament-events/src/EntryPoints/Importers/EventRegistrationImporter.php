<?php

declare(strict_types=1);

namespace AIArmada\FilamentEvents\EntryPoints\Importers;

use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\Events\Features\Registrations\Api\RegistrationsApi;
use AIArmada\FilamentEvents\EntryPoints\Importers\Concerns\AuthorizesImportedRecords;
use AIArmada\FilamentEvents\EntryPoints\Importers\Concerns\ReadsMappedImportData;
use Filament\Actions\Imports\Exceptions\RowImportFailedException;
use Filament\Actions\Imports\ImportColumn;
use Filament\Actions\Imports\Importer;
use Filament\Actions\Imports\Models\Import;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\Rule;
use LogicException;

final class EventRegistrationImporter extends Importer
{
    use AuthorizesImportedRecords;
    use ReadsMappedImportData;

    /**
     * @return class-string<Model>
     */
    public static function getModel(): string
    {
        return ModelClassGuard::assertModelClass(app(RegistrationsApi::class)->registrationModelClass());
    }

    public static function getColumns(): array
    {
        return [
            ImportColumn::make('event_id')
                ->requiredMapping()
                ->rules(['required', 'uuid'])
                ->label('Event ID'),
            ImportColumn::make('event_occurrence_id')
                ->rules(['nullable', 'uuid'])
                ->label('Occurrence ID'),
            ImportColumn::make('registration_type')
                ->requiredMapping()
                ->rules(['required', 'string', 'max:64'])
                ->label('Registration Type'),
            ImportColumn::make('status')
                ->requiredMapping()
                ->rules(['required', Rule::in(array_keys(app(RegistrationsApi::class)->registrationStatusOptions()))])
                ->fillRecordUsing(static function (): void {})
                ->label('Status'),
            ImportColumn::make('source')
                ->requiredMapping()
                ->rules(['required', 'string', 'max:64'])
                ->label('Source'),
            ImportColumn::make('total_participants')
                ->numeric()
                ->rules(['nullable', 'integer', 'min:1', 'max:2147483647'])
                ->label('Total Participants'),
            ImportColumn::make('total_amount')
                ->numeric()
                ->rules(['nullable', 'integer', 'min:0'])
                ->label('Total Amount'),
            ImportColumn::make('currency')
                ->rules(['nullable', 'string', 'max:16'])
                ->label('Currency'),
        ];
    }

    public function resolveRecord(): Model
    {
        return static::newRegistration();
    }

    private static function newRegistration(): Model
    {
        $registrationClass = static::getModel();
        $record = new $registrationClass;

        if (! $record instanceof Model) {
            throw new LogicException('Configured registration model must extend Model.');
        }

        return $record;
    }

    protected function beforeCreate(): void
    {
        $this->authorizeRecordCreate();
    }

    public function saveRecord(): void
    {
        try {
            $registrationId = app(RegistrationsApi::class)->importRegistration($this->mappedImportData(), $this->resolveImportUser());
            $model = static::getModel();
            $this->record = $model::query()->findOrFail($registrationId);
        } catch (AuthorizationException | ModelNotFoundException) {
            throw new RowImportFailedException('The selected event registration could not be imported in the current scope.');
        }
    }

    public static function getCompletedNotificationBody(Import $import): string
    {
        $body = 'Your event registration import has completed and ' . number_format($import->successful_rows) . ' ' . str('row')->plural($import->successful_rows) . ' imported.';

        if ($failedRowsCount = $import->getFailedRowsCount()) {
            $body .= ' ' . number_format($failedRowsCount) . ' ' . str('row')->plural($failedRowsCount) . ' failed to import.';
        }

        return $body;
    }
}
