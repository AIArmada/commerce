<?php

declare(strict_types=1);

namespace AIArmada\FilamentEvents\Resources\EventSessionResource\Pages;

use AIArmada\Events\Features\Catalog\Actions\ArchiveScheduleRecordAction;
use AIArmada\Events\Features\Catalog\Actions\UpdateEventSessionAction;
use AIArmada\Events\Features\Catalog\Models\EventSession;
use AIArmada\Events\Features\Catalog\States\OccurrenceStatus\Archived;
use AIArmada\FilamentEvents\Resources\EventSessionResource;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use LogicException;

final class EditEventSession extends EditRecord
{
    protected static string $resource = EventSessionResource::class;

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        if (! $record instanceof EventSession) {
            throw new LogicException('Unexpected session record.');
        }

        Gate::forUser(Filament::auth()->user())->authorize('update', $record);

        $updated = app(UpdateEventSessionAction::class)->handle($record, $data)['session'];
        $this->record = $updated;

        return $updated;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('archive')
                ->label('Archive')
                ->color('warning')
                ->requiresConfirmation()
                ->authorize(fn (EventSession $record): bool => Gate::forUser(Filament::auth()->user())->allows('delete', $record))
                ->visible(fn (EventSession $record): bool => $record->status->canTransitionTo(Archived::class))
                ->action(function (EventSession $record): void {
                    app(ArchiveScheduleRecordAction::class)->handle('session', (string) $record->getKey(), Filament::auth()->user());
                    $this->refreshFormData(['status', 'archived_at']);
                }),
        ];
    }
}
