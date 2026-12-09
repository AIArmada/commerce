<?php

declare(strict_types=1);

namespace AIArmada\FilamentCart\Resources\ConditionResource\Pages;

use AIArmada\Cart\Features\Conditions\Api\ConditionsApi;
use AIArmada\FilamentCart\Resources\ConditionResource;
use Filament\Actions;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

final class EditCondition extends EditRecord
{
    protected static string $resource = ConditionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('removeFromAllCarts')
                ->label('Remove from All Carts')
                ->icon('heroicon-o-trash')
                ->color('danger')
                ->requiresConfirmation()
                ->modalHeading('Remove Condition from All Carts')
                ->modalDescription('This will immediately remove this condition from all active carts. This action cannot be undone.')
                ->modalSubmitActionLabel('Yes, Remove from All Carts')
                ->visible(fn (Model $record): bool => (bool) $record->getAttribute('is_global') && ConditionResource::canEdit($record))
                ->action(function (Model $record): void {
                    $conditions = app(ConditionsApi::class);
                    $conditions->requireOwnedCondition((string) $record->getKey());
                    $conditions->dispatchRemoveConditionFromAllCarts((string) $record->getKey());

                    Notification::make()
                        ->title('Removal Queued')
                        ->body('The condition is being removed from all carts in the background.')
                        ->success()
                        ->send();
                }),

            Actions\DeleteAction::make()
                ->visible(fn (Model $record): bool => ConditionResource::canDelete($record))
                ->using(function (Model $record): void {
                    app(ConditionsApi::class)->deleteCondition((string) $record->getKey());
                }),
        ];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $data['rules'] = app(ConditionsApi::class)->normalizeRulesDefinition(
            is_array($data['rules'] ?? null) ? $data['rules'] : null,
            ! empty($data['rules']['factory_keys'] ?? [])
        );

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $modelClass = static::getResource()::getModel();

        if (! $record instanceof $modelClass) {
            throw new InvalidArgumentException('Invalid Condition record.');
        }

        app(ConditionsApi::class)->updateCondition((string) $record->getKey(), $data);

        return $record->refresh();
    }
}
