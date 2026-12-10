<?php

declare(strict_types=1);

namespace AIArmada\FilamentEvents\EntryPoints\Importers;

use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\Events\Features\Catalog\Api\CatalogApi;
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

final class EventSessionImporter extends Importer
{
    use AuthorizesImportedRecords;
    use ReadsMappedImportData;

    /**
     * @return class-string<Model>
     */
    public static function getModel(): string
    {
        return ModelClassGuard::assertModelClass(app(CatalogApi::class)->sessionModelClass());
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
                ->rules(['required', Rule::in(array_keys(app(CatalogApi::class)->occurrenceStatusOptions()))])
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

    public function resolveRecord(): Model
    {
        $sessionClass = static::getModel();
        $record = new $sessionClass;

        if (! $record instanceof Model) {
            throw new LogicException('Configured session model must extend Model.');
        }

        return $record;
    }

    public function beforeCreate(): void
    {
        $this->authorizeRecordCreate();
    }

    public function saveRecord(): void
    {
        try {
            $sessionId = app(CatalogApi::class)->importEventSession($this->mappedImportData(), $this->resolveImportUser());
            $model = static::getModel();
            $this->record = $model::query()->findOrFail($sessionId);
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
