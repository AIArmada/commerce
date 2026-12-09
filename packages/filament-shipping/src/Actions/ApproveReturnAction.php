<?php

declare(strict_types=1);

namespace AIArmada\FilamentShipping\Actions;

use AIArmada\FilamentShipping\Support\StatusValue;
use AIArmada\Shipping\Features\Returns\Api\ApproveReturn;
use AIArmada\Shipping\Features\Returns\Api\ReturnsApi;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;

final readonly class ApproveReturnAction
{
    public static function make(?string $name = null): Action
    {
        return Action::make($name ?? 'approve')
            ->name('approve')
            ->label('Approve')
            ->icon(Heroicon::OutlinedCheck)
            ->color('success')
            ->requiresConfirmation()
            ->modalHeading('Approve Return')
            ->modalDescription('Approve this return authorization request.')
            ->form([
                Forms\Components\Textarea::make('notes')
                    ->label('Approval Notes')
                    ->placeholder('Optional notes about this approval...')
                    ->rows(3),
            ])
            ->visible(fn (Model $record, ReturnsApi $returnsApi): bool => $returnsApi->isPendingStatus(StatusValue::fromRecord($record)))
            ->authorize(fn (Model $record): bool => Filament::auth()->user()?->can('approve', $record) ?? false)
            ->action(static function (Model $record, array $data, ApproveReturn $approveReturn): void {
                $user = Filament::auth()->user();
                abort_unless($user !== null && $record->exists && $user->can('approve', $record), 403);

                $approveReturn->execute((string) $record->getKey(), $data['notes'] ?? null, (string) $user->getAuthIdentifier());

                Notification::make()
                    ->title('Return Approved')
                    ->body("RMA #{$record->getAttribute('rma_number')} has been approved.")
                    ->success()
                    ->send();
            });
    }
}
