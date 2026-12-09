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

final readonly class ShipAction
{
    public static function make(?string $name = null): Action
    {
        return Action::make($name ?? 'ship')
            ->name('ship')
            ->label('Ship')
            ->icon(Heroicon::OutlinedTruck)
            ->color('success')
            ->requiresConfirmation()
            ->modalHeading('Ship Package')
            ->modalDescription('This will create the shipment with the carrier and generate tracking.')
            ->visible(fn (Model $record, ShipmentsApi $shipmentsApi): bool => $shipmentsApi->isPendingStatus(StatusValue::fromRecord($record)))
            ->authorize(fn (Model $record): bool => Filament::auth()->user()?->can('ship', $record) ?? false)
            ->action(static function (Model $record, ShipmentOperations $operations): void {
                $user = Filament::auth()->user();
                abort_unless($user !== null && $record->exists && $user->can('ship', $record), 403);

                try {
                    $operations->ship((string) $record->getKey());

                    $record->refresh();

                    Notification::make()
                        ->title('Shipment Created')
                        ->body("Tracking: {$record->getAttribute('tracking_number')}")
                        ->success()
                        ->send();
                } catch (Throwable $e) {
                    report($e);

                    Notification::make()
                        ->title('Shipment Failed')
                        ->body('Unable to create shipment. Please try again or check logs.')
                        ->danger()
                        ->send();
                }
            });
    }

    public static function bulkAction(?string $name = null): BulkAction
    {
        return BulkAction::make($name ?? 'bulk_ship')
            ->label('Ship Selected')
            ->icon(Heroicon::OutlinedTruck)
            ->color('success')
            ->requiresConfirmation()
            ->modalHeading('Ship Selected Packages')
            ->modalDescription('This will create shipments with carriers for all selected pending packages.')
            ->deselectRecordsAfterCompletion()
            ->authorize(fn (): bool => Filament::auth()->user()?->can('shipping.shipments.ship') ?? false)
            ->action(static function (Collection $records, BulkShipmentOperations $bulkOperations, ShipmentsApi $shipmentsApi): void {
                $user = Filament::auth()->user();

                if ($user === null) {
                    Notification::make()
                        ->title('Authentication Required')
                        ->body('Please sign in to ship shipments.')
                        ->danger()
                        ->send();

                    return;
                }

                abort_unless($user->can('shipping.shipments.ship'), 403);

                $pendingShipments = $records->filter(
                    fn ($record): bool => $record instanceof Model
                        && $record->exists
                        && $shipmentsApi->isPendingStatus(StatusValue::fromRecord($record))
                        && $user->can('ship', $record)
                );

                if ($pendingShipments->isEmpty()) {
                    Notification::make()
                        ->title('No Pending Shipments')
                        ->body('None of the selected records are pending shipments.')
                        ->warning()
                        ->send();

                    return;
                }

                $result = $bulkOperations->ship(
                    array_values($pendingShipments->map(fn (Model $shipment): string => (string) $shipment->getKey())->unique()->all()),
                );
                $successCount = $result->succeeded;
                $failCount = $result->failed;

                if ($successCount > 0) {
                    Notification::make()
                        ->title('Shipments Created')
                        ->body("{$successCount} shipment(s) created successfully.")
                        ->success()
                        ->send();
                }

                if ($failCount > 0) {
                    Notification::make()
                        ->title('Some Shipments Failed')
                        ->body("{$failCount} shipment(s) failed to create.")
                        ->warning()
                        ->send();
                }
            });
    }
}
