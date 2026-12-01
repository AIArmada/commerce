<?php

declare(strict_types=1);

namespace AIArmada\FilamentReferences\Resources\ReferenceResource\Pages;

use AIArmada\CommerceSupport\Filament\Concerns\VerifiesRecordOwnerContext;
use AIArmada\FilamentReferences\Actions\ManageReferenceContributors;
use AIArmada\FilamentReferences\Resources\ReferenceResource;
use AIArmada\References\Actions\TransitionReferenceStatus;
use AIArmada\References\Enums\ReferenceStatus;
use AIArmada\References\Models\Reference;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class ViewReference extends ViewRecord
{
    use VerifiesRecordOwnerContext;

    protected static string $resource = ReferenceResource::class;

    #[Unexposed]
    public function hydrate(): void
    {
        try {
            parent::hydrate();
        } catch (HttpExceptionInterface $exception) {
            if ($exception->getStatusCode() === 403) {
                $this->hydrateVerifiesRecordOwnerContext();
            }

            throw $exception;
        }
    }

    protected function failOwnerGuard(): void
    {
        abort(404);
    }

    protected function resolveRecord(int | string $key): Model
    {
        $record = parent::resolveRecord($key);
        $relations = ['parent:id,title,owner_type,owner_id', 'contributors'];

        if (config('filament-references.features.media', true)) {
            $relations[] = 'media';
        }

        return $record->loadMissing($relations);
    }

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make()
                ->visible(fn (Reference $record): bool => ReferenceResource::canEdit($record)),
            Action::make('transitionStatus')
                ->label('Change status')
                ->fillForm(fn (Reference $record): array => ['status' => $record->status->value])
                ->authorize(fn (Reference $record): bool => ReferenceResource::canEdit($record))
                ->schema([
                    Select::make('status')
                        ->options(collect(ReferenceStatus::cases())->mapWithKeys(fn (ReferenceStatus $status): array => [$status->value => $status->label()])->all())
                        ->rule(Rule::enum(ReferenceStatus::class))
                        ->required(),
                ])
                ->action(function (Action $action, Reference $record, array $data): void {
                    abort_if(ReferenceResource::isReadOnly(), 403);
                    Gate::forUser(Filament::auth()->user())->authorize('update', $record);

                    try {
                        app(TransitionReferenceStatus::class)->handle($record, ReferenceStatus::from($data['status']));
                    } catch (ValidationException $exception) {
                        Notification::make()->title('Status not updated')->body($exception->getMessage())->danger()->send();
                        $action->halt();
                    }

                    $record->refresh();
                    Notification::make()->title('Status updated')->success()->send();
                }),
            ManageReferenceContributors::make(),
            DeleteAction::make()
                ->authorize(fn (Reference $record): bool => ReferenceResource::canDelete($record))
                ->modalDescription('This permanently deletes the reference and its entire descendant hierarchy, including contributor links and media.'),
        ];
    }
}
