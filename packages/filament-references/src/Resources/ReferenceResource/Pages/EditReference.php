<?php

declare(strict_types=1);

namespace AIArmada\FilamentReferences\Resources\ReferenceResource\Pages;

use AIArmada\CommerceSupport\Filament\Concerns\VerifiesRecordOwnerContext;
use AIArmada\FilamentReferences\Resources\ReferenceResource;
use AIArmada\FilamentReferences\Support\FormValidation;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

final class EditReference extends EditRecord
{
    use VerifiesRecordOwnerContext;

    protected static string $resource = ReferenceResource::class;

    #[Unexposed]
    public function hydrate(): void
    {
        $this->hydrateVerifiesRecordOwnerContext();

        parent::hydrate();
    }

    #[Unexposed]
    public function hydrateCanAuthorizeAccess(): void
    {
        $this->hydrateVerifiesRecordOwnerContext();

        parent::hydrateCanAuthorizeAccess();
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        try {
            return parent::handleRecordUpdate($record, $data);
        } catch (ValidationException $exception) {
            throw FormValidation::forData($exception);
        }
    }

    protected function failOwnerGuard(): void
    {
        abort(404);
    }
}
