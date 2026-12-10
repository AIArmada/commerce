<?php

declare(strict_types=1);

namespace AIArmada\FilamentInventory\Actions;

use AIArmada\Inventory\Features\Replenishment\Api\ReplenishmentApi;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

final readonly class ApproveReorderSuggestionAction
{
    public static function make(string $name = 'approve'): Action
    {
        return Action::make($name)
            ->label('Approve')
            ->icon('heroicon-o-check')
            ->color('success')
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

                $approved = $replenishmentApi->approveReorderSuggestion((string) $record->getKey(), Auth::id() === null ? null : (string) Auth::id());

                if (! $approved) {
                    Notification::make()
                        ->title('No changes')
                        ->body('This suggestion can no longer be approved (it may already be processed).')
                        ->warning()
                        ->send();

                    return;
                }

                Notification::make()
                    ->title('Approved')
                    ->body('Reorder suggestion approved.')
                    ->success()
                    ->send();
            });
    }
}
