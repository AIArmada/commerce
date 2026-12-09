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

final readonly class CancelShipmentAction
{
    public static function make(?string $name = null): Action
    {
        return Action::make($name ?? 'cancel')
            ->name('cancel')
            ->label('Cancel')
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading('Cancel Shipment')
            ->modalDescription('Are you sure you want to cancel this shipment? This action cannot be undone.')
            ->visible(fn (Model $record, ShipmentsApi $shipmentsApi): bool => $shipmentsApi->isCancellableStatus(StatusValue::fromRecord($record)))
            ->authorize(fn (Model $record): bool => Filament::auth()->user()?->can('cancel', $record) ?? false)
            ->action(static function (Model $record, ShipmentOperations $operations): void {
                $user = Filament::auth()->user();
                abort_unless($user !== null && $record->exists && $user->can('cancel', $record), 403);

                try {
                    $operations->cancel((string) $record->getKey());

                    Notification::make()
                        ->title('Shipment Cancelled')
                        ->success()
                        ->send();
                } catch (Throwable $e) {
                    report($e);

                    Notification::make()
                        ->title('Cancellation Failed')
                        ->body('Unable to cancel shipment. Please try again or check logs.')
                        ->danger()
                        ->send();
                }
            });
    }

    public static function bulkAction(?string $name = null): BulkAction
    {
        return BulkAction::make($name ?? 'bulk_cancel')
            ->label('Cancel Selected')
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading('Cancel Selected Shipments')
            ->modalDescription('Are you sure you want to cancel all selected shipments? This action cannot be undone.')
            ->deselectRecordsAfterCompletion()
            ->authorize(fn (): bool => Filament::auth()->user()?->can('shipping.shipments.cancel') ?? false)
            ->action(static function (Collection $records, BulkShipmentOperations $bulkOperations, ShipmentsApi $shipmentsApi): void {
                $user = Filament::auth()->user();

                if ($user === null) {
                    Notification::make()
                        ->title('Authentication Required')
                        ->body('Please sign in to cancel shipments.')
                        ->danger()
                        ->send();

                    return;
                }

                abort_unless($user->can('shipping.shipments.cancel'), 403);

                $cancellableShipments = $records->filter(
                    fn ($record): bool => $record instanceof Model
                        && $record->exists
                        && $shipmentsApi->isCancellableStatus(StatusValue::fromRecord($record))
                        && $user->can('cancel', $record)
                );

                if ($cancellableShipments->isEmpty()) {
                    Notification::make()
                        ->title('No Cancellable Shipments')
                        ->body('None of the selected records can be cancelled.')
                        ->warning()
                        ->send();

                    return;
                }

                $result = $bulkOperations->cancel(
                    array_values($cancellableShipments->map(fn (Model $shipment): string => (string) $shipment->getKey())->unique()->all()),
                );
                $successCount = $result->succeeded;
                $failCount = $result->failed;

                if ($successCount > 0) {
                    Notification::make()
                        ->title('Shipments Cancelled')
                        ->body("{$successCount} shipment(s) cancelled successfully.")
                        ->success()
                        ->send();
                }

                if ($failCount > 0) {
                    Notification::make()
                        ->title('Some Cancellations Failed')
                        ->body("{$failCount} shipment(s) could not be cancelled.")
                        ->warning()
                        ->send();
                }
            });
    }
}
