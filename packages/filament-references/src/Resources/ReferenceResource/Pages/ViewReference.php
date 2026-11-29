<?php

declare(strict_types=1);

namespace AIArmada\FilamentReferences\Resources\ReferenceResource\Pages;

use AIArmada\FilamentReferences\Actions\ManageReferenceContributors;
use AIArmada\FilamentReferences\Resources\ReferenceResource;
use AIArmada\References\Actions\TransitionReferenceStatus;
use AIArmada\References\Enums\ReferenceStatus;
use AIArmada\References\Models\Reference;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Gate;

final class ViewReference extends ViewRecord
{
    protected static string $resource = ReferenceResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make()
                ->visible(fn (Reference $record): bool => ReferenceResource::canEdit($record)),
            Action::make('transitionStatus')
                ->label('Change status')
                ->authorize(fn (Reference $record): bool => ReferenceResource::canEdit($record))
                ->schema([
                    Select::make('status')
                        ->options(collect(ReferenceStatus::cases())->mapWithKeys(fn (ReferenceStatus $status): array => [$status->value => $status->label()])->all())
                        ->required(),
                ])
                ->action(function (Reference $record, array $data): void {
                    abort_if(ReferenceResource::isReadOnly(), 403);
                    Gate::authorize('update', $record);
                    app(TransitionReferenceStatus::class)->handle($record, ReferenceStatus::from($data['status']));
                }),
            ManageReferenceContributors::make(),
            DeleteAction::make()
                ->authorize(fn (Reference $record): bool => ReferenceResource::canDelete($record))
                ->modalDescription('This permanently deletes the reference and its entire descendant hierarchy, including contributor links and media.'),
        ];
    }
}
