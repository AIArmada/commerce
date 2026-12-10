<?php

declare(strict_types=1);

namespace AIArmada\FilamentEvents\EntryPoints\Importers;

use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\Events\Features\Venues\Api\VenuesApi;
use AIArmada\FilamentEvents\EntryPoints\Importers\Concerns\AuthorizesImportedRecords;
use AIArmada\FilamentEvents\EntryPoints\Importers\Concerns\ReadsMappedImportData;
use Filament\Actions\Imports\Exceptions\RowImportFailedException;
use Filament\Actions\Imports\ImportColumn;
use Filament\Actions\Imports\Importer;
use Filament\Actions\Imports\Models\Import;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use LogicException;

final class VenueImporter extends Importer
{
    use AuthorizesImportedRecords;
    use ReadsMappedImportData;

    /**
     * @return class-string<Model>
     */
    public static function getModel(): string
    {
        return ModelClassGuard::assertModelClass(app(VenuesApi::class)->venueModelClass());
    }

    public static function getColumns(): array
    {
        return [
            ImportColumn::make('name')
                ->requiredMapping()
                ->rules(['required', 'string', 'max:255'])
                ->label('Name'),
            ImportColumn::make('slug')
                ->rules(['nullable', 'string', 'max:255'])
                ->label('Slug'),
            ImportColumn::make('venue_type')
                ->requiredMapping()
                ->rules(['required', 'string', 'max:255'])
                ->label('Venue Type'),
            ImportColumn::make('address_id')
                ->label('Primary Address ID')
                ->rules(['nullable', 'uuid'])
                ->ignoreBlankState()
                ->fillRecordUsing(static function (): void {}),
            ImportColumn::make('status')
                ->requiredMapping()
                ->rules(['required', 'string', 'max:255'])
                ->label('Status'),
            ImportColumn::make('phone')
                ->label('Phone')
                ->rules(['nullable', 'string', 'max:255'])
                ->ignoreBlankState()
                ->fillRecordUsing(static function (): void {}),
            ImportColumn::make('email')
                ->label('Email')
                ->rules(['nullable', 'email', 'max:254'])
                ->ignoreBlankState()
                ->fillRecordUsing(static function (): void {}),
        ];
    }

    public function resolveRecord(): Model
    {
        $venueClass = static::getModel();
        $record = new $venueClass;

        if (! $record instanceof Model) {
            throw new LogicException('Configured venue model must extend Model.');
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
            $venueId = app(VenuesApi::class)->importVenue($this->mappedImportData(), $this->resolveImportUser());
            $model = static::getModel();
            $this->record = $model::query()->findOrFail($venueId);
        } catch (AuthorizationException | ModelNotFoundException) {
            throw new RowImportFailedException('The selected venue could not be imported in the current scope.');
        }
    }

    public static function getCompletedNotificationBody(Import $import): string
    {
        $body = 'Your venue import has completed and ' . number_format($import->successful_rows) . ' ' . str('row')->plural($import->successful_rows) . ' imported.';

        if ($failedRowsCount = $import->getFailedRowsCount()) {
            $body .= ' ' . number_format($failedRowsCount) . ' ' . str('row')->plural($failedRowsCount) . ' failed to import.';
        }

        return $body;
    }
}
