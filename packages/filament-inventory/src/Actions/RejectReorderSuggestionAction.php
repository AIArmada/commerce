<?php

declare(strict_types=1);

namespace AIArmada\FilamentInventory\Actions;

use AIArmada\Inventory\Features\Replenishment\Api\ReplenishmentApi;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;

final readonly class RejectReorderSuggestionAction
{
    public static function make(string $name = 'reject'): Action
    {
        return Action::make($name)
            ->label('Reject')
            ->icon('heroicon-o-x-mark')
            ->color('danger')
            ->requiresConfirmation()
            ->authorize('update')
            ->action(function (Model $record, ReplenishmentApi $replenishmentApi): void {
                if (! $replenishmentApi->isReorderSuggestionWritable((string) $record->getKey())) {
                    Notification::make()
                        ->title('Not allowed')
                        ->body('This record is not writable in the current owner context.')
                        ->danger()
                        ->send();

                    return;
                }

                $rejected = $replenishmentApi->rejectReorderSuggestion((string) $record->getKey());

                if (! $rejected) {
                    Notification::make()
                        ->title('No changes')
                        ->body('This suggestion can no longer be rejected (it may already be processed).')
                        ->warning()
                        ->send();

                    return;
                }

                Notification::make()
                    ->title('Rejected')
                    ->body('Reorder suggestion rejected.')
                    ->success()
                    ->send();
            });
    }
}
