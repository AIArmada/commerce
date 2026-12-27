<?php

declare(strict_types=1);

namespace AIArmada\FilamentGrowth\Resources\VariantResource\Pages;

use AIArmada\FilamentGrowth\Authorization\ExperimentAccess;
use AIArmada\FilamentGrowth\Resources\ExperimentResource;
use AIArmada\FilamentGrowth\Resources\VariantResource;
use AIArmada\Growth\Actions\SaveVariant;
use AIArmada\Growth\Models\Variant;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

final class CreateVariant extends CreateRecord
{
    protected static string $resource = VariantResource::class;

    private bool $redirectedWithoutWritableExperiment = false;

    public function mountCanAuthorizeResourceAccess(): void
    {
        if ($this->redirectWithoutWritableExperiment()) {
            return;
        }

        abort_unless(VariantResource::canAccess(), 403);
    }

    public function hydrateCanAuthorizeResourceAccess(): void
    {
        if ($this->redirectWithoutWritableExperiment()) {
            return;
        }

        abort_unless(VariantResource::canAccess(), 403);
    }

    protected function authorizeAccess(): void
    {
        if ($this->redirectWithoutWritableExperiment()) {
            return;
        }

        parent::authorizeAccess();
    }

    private function redirectWithoutWritableExperiment(): bool
    {
        if ($this->redirectedWithoutWritableExperiment) {
            return true;
        }

        if (ExperimentAccess::hasWritableExperiment()) {
            return false;
        }

        $this->redirectedWithoutWritableExperiment = true;

        $hasReadableExperiment = ExperimentAccess::hasReadableExperiment();

        Notification::make()
            ->title($hasReadableExperiment ? 'No writable experiment available' : 'Create an experiment first')
            ->body($hasReadableExperiment
                ? 'You can only add variants to experiments you can edit.'
                : 'Variants belong to an experiment. Create an experiment, then add variants to it.')
            ->warning()
            ->send();

        $this->redirect($hasReadableExperiment || ! ExperimentResource::canCreate()
            ? ExperimentResource::getUrl('index')
            : ExperimentResource::getUrl('create'));

        return true;
    }

    protected function handleRecordCreation(array $data): Model
    {
        ExperimentAccess::authorize('create', Variant::class);

        return app(SaveVariant::class)->create($data);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
