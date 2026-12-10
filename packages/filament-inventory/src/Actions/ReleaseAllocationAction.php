<?php

declare(strict_types=1);

namespace AIArmada\FilamentInventory\Actions;

use AIArmada\Inventory\Features\Reservations\Api\ReservationsApi;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;

final readonly class ReleaseAllocationAction
{
    public static function make(string $name = 'release'): Action
    {
        return Action::make($name)
            ->label('Release')
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->color('danger')
            ->visible(fn ($record): bool => $record->reservation_group_id === null)
            ->authorize('update')
            ->requiresConfirmation()
            ->modalHeading('Release Allocation')
            ->modalDescription('This will release the allocated inventory back to available stock.')
            ->action(function (Model $record, ReservationsApi $reservationsApi): void {
                $released = $reservationsApi->releaseAllocation((string) $record->getKey());

                if ($released <= 0) {
                    Notification::make()
                        ->title('Release Failed')
                        ->body('This allocation is not available for the current owner context (or it has already been released).')
                        ->danger()
                        ->send();

                    return;
                }

                Notification::make()
                    ->title('Allocation Released')
                    ->body("Released {$released} units back to inventory.")
                    ->success()
                    ->send();
            });
    }
}
