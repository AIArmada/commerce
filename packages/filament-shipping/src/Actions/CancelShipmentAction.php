<?php

declare(strict_types=1);

namespace AIArmada\FilamentShipping\Actions;

use AIArmada\CommerceSupport\Authorization\FilamentGate;
use AIArmada\CommerceSupport\Authorization\PermissionKey;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Shipping\Features\Shipments\Api\BulkShipmentOperations;
use AIArmada\Shipping\Features\Shipments\Api\ShipmentOperations;
use AIArmada\Shipping\Features\Shipments\Models\Shipment;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;
use Throwable;

class CancelShipmentAction extends Action
{
    protected function setUp(): void
    {
        parent::setUp();

        $this
            ->name('cancel')
            ->label('Cancel')
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading('Cancel Shipment')
            ->modalDescription('Are you sure you want to cancel this shipment? This action cannot be undone.')
            ->visible(fn (Shipment $record): bool => $record->isCancellable())
            ->authorize(fn (Shipment $record): bool => Filament::auth()->user()?->can('cancel', $record) ?? false)
            ->action(function (Shipment $record): void {
                $user = Filament::auth()->user();
                abort_unless($user !== null && $record->exists && $user->can('cancel', $record), 403);

                try {
                    $operations = app(ShipmentOperations::class);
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

    public static function make(?string $name = null): static
    {
        return parent::make($name ?? 'cancel');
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
            ->authorize(fn (): bool => FilamentGate::allows(PermissionKey::forModel(Shipment::class, 'cancel'))
                && (! OwnerScopeConfigFactory::fromConfig('shipping.owner')->enabled || OwnerUiScope::canCreate(Shipment::class)))
            ->authorizeIndividualRecords('cancel')
            ->action(function (Collection $records): void {
                $user = Filament::auth()->user();

                if ($user === null) {
                    Notification::make()
                        ->title('Authentication Required')
                        ->body('Please sign in to cancel shipments.')
                        ->danger()
                        ->send();

                    return;
                }

                abort_unless(
                    FilamentGate::allowsFor($user, PermissionKey::forModel(Shipment::class, 'cancel'))
                        && (! OwnerScopeConfigFactory::fromConfig('shipping.owner')->enabled || OwnerUiScope::canCreate(Shipment::class)),
                    403,
                );

                $cancellableShipments = $records->filter(
                    fn ($record) => $record instanceof Shipment
                        && $record->exists
                    && $record->isCancellable()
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

                $result = app(BulkShipmentOperations::class)->cancel(
                    array_values($cancellableShipments->map(fn (Shipment $shipment): string => (string) $shipment->getKey())->unique()->all()),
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
