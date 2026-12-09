<?php

declare(strict_types=1);

namespace AIArmada\FilamentShipping\Actions;

use AIArmada\FilamentShipping\Support\StatusValue;
use AIArmada\Shipping\Features\Returns\Api\RejectReturn;
use AIArmada\Shipping\Features\Returns\Api\ReturnsApi;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;

final readonly class RejectReturnAction
{
    public static function make(?string $name = null): Action
    {
        return Action::make($name ?? 'reject')
            ->name('reject')
            ->label('Reject')
            ->icon(Heroicon::OutlinedXMark)
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading('Reject Return')
            ->modalDescription('Reject this return authorization request.')
            ->form([
                Forms\Components\Textarea::make('rejection_reason')
                    ->label('Rejection Reason')
                    ->placeholder('Please provide a reason for rejection...')
                    ->required()
                    ->rows(3),
            ])
            ->visible(fn (Model $record, ReturnsApi $returnsApi): bool => $returnsApi->isPendingStatus(StatusValue::fromRecord($record)))
            ->authorize(fn (Model $record): bool => Filament::auth()->user()?->can('reject', $record) ?? false)
            ->action(static function (Model $record, array $data, RejectReturn $rejectReturn): void {
                $user = Filament::auth()->user();
                abort_unless($user !== null && $record->exists && $user->can('reject', $record), 403);

                $rejectReturn->execute((string) $record->getKey(), $data['rejection_reason'], (string) $user->getAuthIdentifier());

                Notification::make()
                    ->title('Return Rejected')
                    ->body("RMA #{$record->getAttribute('rma_number')} has been rejected.")
                    ->warning()
                    ->send();
            });
    }
}
