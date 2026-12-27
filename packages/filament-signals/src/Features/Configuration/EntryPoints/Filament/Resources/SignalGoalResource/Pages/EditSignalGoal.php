<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Configuration\EntryPoints\Filament\Resources\SignalGoalResource\Pages;

use AIArmada\FilamentSignals\Features\Configuration\EntryPoints\Filament\Resources\SignalGoalResource;
use AIArmada\FilamentSignals\Platform\TrackedPropertyMutationGuard;
use AIArmada\Signals\Features\Reporting\Api\GoalAdministration;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class EditSignalGoal extends EditRecord
{
    protected static string $resource = SignalGoalResource::class;

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        try {
            app(GoalAdministration::class)->update((string) $record->getKey(), $data);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages([
                'data.conditions' => $exception->getMessage(),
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
        return app(TrackedPropertyMutationGuard::class)->sanitize($data);
    }

    public function getTitle(): string
    {
        return 'Edit goal';
    }

    public function getSubheading(): string
    {
        return 'Update what this goal counts and any optional rules around it.';
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
