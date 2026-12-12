<?php

declare(strict_types=1);

namespace AIArmada\FilamentEvents\Actions\Importer;

use AIArmada\Events\Features\Catalog\Actions\ImportEventSessionAction;
use AIArmada\Events\Features\Catalog\Models\EventSession;
use AIArmada\Events\Features\Catalog\States\OccurrenceStatus\OccurrenceStatus;
use AIArmada\Events\Platform\ModelResolver;
use AIArmada\FilamentEvents\Actions\Importer\Concerns\AuthorizesImportedRecords;
use AIArmada\FilamentEvents\Actions\Importer\Concerns\ReadsMappedImportData;
use Filament\Actions\Imports\Exceptions\RowImportFailedException;
use Filament\Actions\Imports\ImportColumn;
use Filament\Actions\Imports\Importer;
use Filament\Actions\Imports\Models\Import;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\Rule;
use LogicException;

final class EventSessionImporter extends Importer
{
    use AuthorizesImportedRecords;
    use ReadsMappedImportData;

    /**
     * @return class-string<EventSession>
     */
    public static function getModel(): string
    {
        /** @var class-string<EventSession> $model */
        $model = ModelResolver::sessionClass();

        return $model;
    }

    public static function getColumns(): array
    {
        return [
            ImportColumn::make('event_id')
                ->requiredMapping()
                ->rules(['required', 'uuid'])
                ->label('Event ID'),
            ImportColumn::make('event_occurrence_id')
                ->requiredMapping()
                ->rules(['required', 'uuid'])
                ->label('Occurrence ID'),
            ImportColumn::make('title')
                ->requiredMapping()
                ->rules(['required', 'string', 'max:255'])
                ->label('Title'),
            ImportColumn::make('slug')
                ->rules(['nullable', 'string', 'max:255'])
                ->label('Slug'),
            ImportColumn::make('summary')
                ->label('Summary'),
            ImportColumn::make('starts_at')
                ->requiredMapping()
                ->rules(['required', 'date'])
                ->label('Starts At'),
            ImportColumn::make('ends_at')
                ->requiredMapping()
                ->rules(['required', 'date'])
                ->label('Ends At'),
            ImportColumn::make('timezone')
                ->requiredMapping()
                ->rules(['required', 'timezone'])
                ->label('Timezone'),
            ImportColumn::make('status')
                ->requiredMapping()
                ->rules(['required', Rule::in(array_keys(OccurrenceStatus::options()))])
                ->label('Status'),
            ImportColumn::make('capacity')
                ->numeric()
                ->rules(['nullable', 'integer', 'min:0', 'max:2147483647'])
                ->label('Capacity'),
            ImportColumn::make('sort_order')
                ->numeric()
                ->rules(['nullable', 'integer', 'min:0', 'max:2147483647'])
                ->label('Sort Order'),
        ];
    }

    public function resolveRecord(): EventSession
    {
        $sessionClass = static::getModel();

        if ($sessionClass !== EventSession::class && ! is_subclass_of($sessionClass, EventSession::class)) {
            throw new LogicException('Configured session model must extend EventSession.');
        }

        return new $sessionClass;
    }

    public function beforeCreate(): void
    {
        $this->authorizeRecordCreate();
    }

    public function saveRecord(): void
    {
        try {
            $this->record = app(ImportEventSessionAction::class)->handle($this->mappedImportData(), $this->resolveImportUser());
        } catch (AuthorizationException | ModelNotFoundException) {
            throw new RowImportFailedException('The selected event session could not be imported in the current scope.');
        }
    }

    public static function getCompletedNotificationBody(Import $import): string
    {
        $body = 'Your event session import has completed and ' . number_format($import->successful_rows) . ' ' . str('row')->plural($import->successful_rows) . ' imported.';

        if ($failedRowsCount = $import->getFailedRowsCount()) {
            $body .= ' ' . number_format($failedRowsCount) . ' ' . str('row')->plural($failedRowsCount) . ' failed to import.';
        }

        return $body;
    }
}
