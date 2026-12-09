<?php

declare(strict_types=1);

namespace AIArmada\FilamentEvents\Resources\EventOccurrenceResource\Pages;

use AIArmada\Events\Features\Catalog\Api\CatalogApi;
use AIArmada\FilamentEvents\Resources\EventOccurrenceResource;
use AIArmada\FilamentEvents\Support\EventStatePresentation;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use LogicException;

final class EditEventOccurrence extends EditRecord
{
    protected static string $resource = EventOccurrenceResource::class;

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $modelClass = static::getResource()::getModel();

        if (! $record instanceof $modelClass) {
            throw new LogicException('Unexpected occurrence record.');
        }

        Gate::forUser(Filament::auth()->user())->authorize('update', $record);

        app(CatalogApi::class)->updateEventOccurrence((string) $record->getKey(), $data);

        return $record->refresh();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('archive')
                ->label('Archive')
                ->color('warning')
                ->requiresConfirmation()
                ->authorize(fn (Model $record): bool => Gate::forUser(Filament::auth()->user())->allows('delete', $record))
                ->visible(fn (Model $record): bool => EventStatePresentation::canTransition($record->getAttribute('status'), 'archived'))
                ->action(function (Model $record): void {
                    app(CatalogApi::class)->archiveScheduleRecord('occurrence', (string) $record->getKey(), Filament::auth()->user());
                    $this->refreshFormData(['status', 'archived_at']);
                }),
        ];
    }
}
