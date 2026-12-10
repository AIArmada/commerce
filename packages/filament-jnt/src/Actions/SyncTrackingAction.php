<?php

declare(strict_types=1);

namespace AIArmada\FilamentJnt\Actions;

use AIArmada\Jnt\Features\Orders\Api\OrdersApi;
use AIArmada\Jnt\Features\Orders\Api\SyncStoredTracking;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Throwable;

final readonly class SyncTrackingAction
{
    public static function make(): Action
    {
        $syncTracking = app(SyncStoredTracking::class);
        $orders = app(OrdersApi::class);

        return Action::make('syncTracking')
            ->label('Sync Tracking')
            ->icon(Heroicon::ArrowPath)
            ->color('info')
            ->requiresConfirmation()
            ->authorize(fn (Model $record): bool => self::authorized($record))
            ->modalHeading('Sync Tracking Information')
            ->modalDescription('This will fetch the latest tracking information from J&T Express. Continue?')
            ->modalSubmitActionLabel('Sync Now')
            ->action(function (Model $record) use ($syncTracking, $orders): void {
                if (Filament::auth()?->user() === null) {
                    Notification::make()
                        ->title('Authentication Required')
                        ->body('Please sign in to sync tracking.')
                        ->danger()
                        ->send();

                    return;
                }

                if (! self::authorized($record) || ! self::recordIsAccessible($record, $orders)) {
                    Notification::make()
                        ->title('Not Authorized')
                        ->body('You do not have access to this shipping order.')
                        ->danger()
                        ->send();

                    return;
                }

                try {
                    $syncTracking->execute((string) $record->getKey());

                    $record->refresh();

                    Notification::make()
                        ->title('Tracking Synced')
                        ->body('Tracking information has been updated successfully.')
                        ->success()
                        ->send();
                } catch (Throwable $e) {
                    report($e);

                    Notification::make()
                        ->title('Sync Failed')
                        ->body('Unable to sync tracking. Please try again or check logs.')
                        ->danger()
                        ->send();
                }
            })
            ->visible(fn (Model $record): bool => $record->getAttribute('tracking_number') !== null);
    }

    private static function authorized(Model $record): bool
    {
        $user = Filament::auth()->user();

        return $user !== null && Gate::forUser($user)->allows('update', $record);
    }

    private static function recordIsAccessible(Model $record, OrdersApi $orders): bool
    {
        if (! Str::isUuid((string) $record->getKey())) {
            return false;
        }

        return $orders->isAccessible((string) $record->getKey(), $record->exists);
    }
}
