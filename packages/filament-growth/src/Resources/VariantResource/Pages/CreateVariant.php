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
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Database\Eloquent\Model;

final class CreateVariant extends CreateRecord
{
    protected static string $resource = VariantResource::class;

    private bool $redirectedWithoutWritableExperiment = false;

    #[Unexposed]
    public function mountCanAuthorizeResourceAccess(): void
    {
        if (! $this->redirectedWithoutWritableExperiment) {
            parent::mountCanAuthorizeResourceAccess();
        }
    }

    #[Unexposed]
    public function mount(): void
    {
        if (ExperimentAccess::hasWritableExperiment()) {
            parent::mount();

            return;
        }

        abort_unless(ExperimentResource::isAvailableInPanel(), 403);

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
