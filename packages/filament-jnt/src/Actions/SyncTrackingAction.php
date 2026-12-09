<?php

declare(strict_types=1);

namespace AIArmada\FilamentJnt\Actions;

use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Jnt\Features\Orders\Api\SyncStoredTracking;
use AIArmada\Jnt\Features\Orders\Models\JntOrder;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Throwable;

final readonly class SyncTrackingAction
{
    public static function make(): Action
    {
        return Action::make('syncTracking')
            ->label('Sync Tracking')
            ->icon(Heroicon::ArrowPath)
            ->color('info')
            ->requiresConfirmation()
            ->authorize(fn (JntOrder $record): bool => self::authorized($record))
            ->modalHeading('Sync Tracking Information')
            ->modalDescription('This will fetch the latest tracking information from J&T Express. Continue?')
            ->modalSubmitActionLabel('Sync Now')
            ->action(function (JntOrder $record): void {
                if (Filament::auth()?->user() === null) {
                    Notification::make()
                        ->title('Authentication Required')
                        ->body('Please sign in to sync tracking.')
                        ->danger()
                        ->send();

                    return;
                }

                if (! self::authorized($record) || ! self::recordIsAccessible($record)) {
                    Notification::make()
                        ->title('Not Authorized')
                        ->body('You do not have access to this shipping order.')
                        ->danger()
                        ->send();

                    return;
                }

                try {
                    app(SyncStoredTracking::class)->execute((string) $record->getKey());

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
            ->visible(fn (JntOrder $record): bool => $record->tracking_number !== null);
    }

    private static function authorized(JntOrder $record): bool
    {
        $user = Filament::auth()->user();

        return $user !== null && Gate::forUser($user)->allows('update', $record);
    }

    private static function recordIsAccessible(JntOrder $record): bool
    {
        if (! $record->exists || ! Str::isUuid((string) $record->getKey())) {
            return false;
        }

        if (! OwnerScopeConfigFactory::forModelClass(JntOrder::class)->enabled) {
            return true;
        }

        try {
            OwnerWriteGuard::findOrFailForOwner(JntOrder::class, $record->getKey());

            return true;
        } catch (Throwable) {
            return false;
        }
    }
}
