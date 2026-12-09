<?php

declare(strict_types=1);

namespace AIArmada\FilamentShipping\Actions;

use AIArmada\FilamentShipping\Support\StatusValue;
use AIArmada\Shipping\Features\Shipments\Api\BulkShipmentOperations;
use AIArmada\Shipping\Features\Shipments\Api\ShipmentOperations;
use AIArmada\Shipping\Features\Shipments\Api\ShipmentsApi;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Throwable;

final readonly class SyncTrackingAction
{
    public static function make(?string $name = null): Action
    {
        return Action::make($name ?? 'sync_tracking')
            ->name('sync_tracking')
            ->label('Sync Tracking')
            ->icon(Heroicon::OutlinedArrowPath)
            ->color('info')
            ->visible(fn (Model $record): bool => $record->getAttribute('tracking_number') !== null)
            ->authorize(fn (Model $record): bool => Filament::auth()->user()?->can('syncTracking', $record) ?? false)
            ->action(static function (Model $record, ShipmentOperations $operations, ShipmentsApi $shipmentsApi): void {
                $user = Filament::auth()->user();
                abort_unless($user !== null && $record->exists && $user->can('syncTracking', $record), 403);

                try {
                    $operations->syncTracking((string) $record->getKey());
                    $record->refresh();

                    Notification::make()
                        ->title('Tracking Updated')
                        ->body('Status: ' . $shipmentsApi->statusLabel(StatusValue::fromRecord($record)))
                        ->success()
                        ->send();
                } catch (Throwable $e) {
                    report($e);

                    Notification::make()
                        ->title('Tracking Sync Failed')
                        ->body('Unable to sync tracking. Please try again or check logs.')
                        ->danger()
                        ->send();
                }
            });
    }

    public static function bulkAction(?string $name = null): BulkAction
    {
        return BulkAction::make($name ?? 'bulk_sync_tracking')
            ->label('Sync Tracking')
            ->icon(Heroicon::OutlinedArrowPath)
            ->color('info')
            ->deselectRecordsAfterCompletion()
            ->authorize(fn (): bool => Filament::auth()->user()?->can('shipping.shipments.sync-tracking') ?? false)
            ->action(static function (Collection $records, BulkShipmentOperations $bulkOperations): void {
                $user = Filament::auth()->user();

                if ($user === null) {
                    Notification::make()
                        ->title('Authentication Required')
                        ->body('Please sign in to sync tracking.')
                        ->danger()
                        ->send();

                    return;
                }

                abort_unless($user->can('shipping.shipments.sync-tracking'), 403);

                $trackableShipments = $records->filter(
                    fn ($record): bool => $record instanceof Model
                        && $record->exists
                        && $record->getAttribute('tracking_number') !== null
                        && $user->can('syncTracking', $record)
                );

                if ($trackableShipments->isEmpty()) {
                    Notification::make()
                        ->title('No Trackable Shipments')
                        ->body('None of the selected records have tracking numbers.')
                        ->warning()
                        ->send();

                    return;
                }

                $result = $bulkOperations->syncTracking(
                    array_values($trackableShipments->map(fn (Model $shipment): string => (string) $shipment->getKey())->unique()->all()),
                );
                $successCount = $result->succeeded;
                $failCount = $result->failed;

                if ($successCount > 0) {
                    Notification::make()
                        ->title('Tracking Updated')
                        ->body("{$successCount} shipment(s) updated successfully.")
                        ->success()
                        ->send();
                }

                if ($failCount > 0) {
                    Notification::make()
                        ->title('Some Updates Failed')
                        ->body("{$failCount} shipment(s) could not be updated.")
                        ->warning()
                        ->send();
                }
            });
    }
}
