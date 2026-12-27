<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Configuration\EntryPoints\Filament\Resources\SignalGoalResource\Pages;

use AIArmada\FilamentSignals\Features\Configuration\EntryPoints\Filament\Resources\SignalGoalResource;
use AIArmada\FilamentSignals\Platform\TrackedPropertyMutationGuard;
use AIArmada\Signals\Features\Reporting\Api\GoalAdministration;
use AIArmada\Signals\Features\Reporting\Models\SignalGoal;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class CreateSignalGoal extends CreateRecord
{
    protected static string $resource = SignalGoalResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        try {
            $id = app(GoalAdministration::class)->create($data);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages([
                'data.conditions' => $exception->getMessage(),
            ]);
        }

        return SignalGoal::query()->findOrFail($id);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return app(TrackedPropertyMutationGuard::class)->sanitize($data);
    }

    public function getTitle(): string
    {
        return 'Create goal';
    }

    public function getSubheading(): string
    {
        return 'Choose the success event you want to track, then narrow it with optional rules.';
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
