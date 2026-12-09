<?php

declare(strict_types=1);

namespace AIArmada\FilamentShipping\Resources\ShipmentResource\Pages;

use AIArmada\FilamentShipping\Actions\PrintLabelAction;
use AIArmada\FilamentShipping\Resources\ReturnAuthorizationResource;
use AIArmada\FilamentShipping\Resources\ShipmentResource;
use AIArmada\FilamentShipping\Support\StatusValue;
use AIArmada\Shipping\Enums\ReturnReason;
use AIArmada\Shipping\Features\Returns\Api\PackageReturnWorkflow;
use AIArmada\Shipping\Features\Returns\Api\ReturnsApi;
use AIArmada\Shipping\Features\Shipments\Api\ShipmentOperations;
use AIArmada\Shipping\Features\Shipments\Api\ShipmentsApi;
use Exception;
use Filament\Actions;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Database\Eloquent\Model;

class ViewShipment extends ViewRecord
{
    protected static string $resource = ShipmentResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\EditAction::make(),

            Actions\Action::make('return_package')
                ->label('Return Package Unit')
                ->visible(fn (Model $record): bool => $record->getAttribute('shipped_at') !== null
                    && app(ShipmentsApi::class)->hasPackageUnitItems((string) $record->getKey()))
                ->authorize(fn (): bool => auth()->user()?->can('create', app(ReturnsApi::class)->returnAuthorizationModelClass()) ?? false)
                ->schema(fn (Model $record): array => [
                    Select::make('unit')
                        ->label('Package Unit')
                        ->options(fn (): array => app(PackageReturnWorkflow::class)->shippedUnits((string) $record->getKey()))
                        ->required(),
                    Select::make('reason')
                        ->options(collect(ReturnReason::cases())->mapWithKeys(fn (ReturnReason $reason): array => [
                            $reason->value => $reason->getLabel(),
                        ])->all())
                        ->required(),
                ])
                ->action(function (Model $record, array $data): void {
                    [$itemId, $ordinal] = explode(':', $data['unit'], 2);
                    $rmaId = app(PackageReturnWorkflow::class)->request((string) $record->getKey(), $itemId, (int) $ordinal, $data['reason']);

                    $this->redirect(ReturnAuthorizationResource::getUrl('view', ['record' => $rmaId]));
                }),

            Actions\Action::make('ship')
                ->label('Ship')
                ->icon('heroicon-o-paper-airplane')
                ->color('success')
                ->requiresConfirmation()
                ->visible(fn (Model $record): bool => app(ShipmentsApi::class)->isPendingStatus(StatusValue::fromRecord($record)))
                ->authorize(fn (Model $record): bool => auth()->user()?->can('ship', $record) ?? false)
                ->action(function (Model $record): void {
                    try {
                        app(ShipmentOperations::class)->ship((string) $record->getKey());
                        $record->refresh();

                        Notification::make()
                            ->title('Shipment Shipped')
                            ->body("Tracking number: {$record->getAttribute('tracking_number')}")
                            ->success()
                            ->send();
                    } catch (Exception $e) {
                        report($e);

                        Notification::make()
                            ->title('Ship Failed')
                            ->body('The operation failed. Please check the logs.')
                            ->danger()
                            ->send();
                    }
                }),

            Actions\Action::make('cancel')
                ->label('Cancel')
                ->icon('heroicon-o-x-mark')
                ->color('danger')
                ->requiresConfirmation()
                ->visible(fn (Model $record): bool => app(ShipmentsApi::class)->isCancellableStatus(StatusValue::fromRecord($record)))
                ->authorize(fn (Model $record): bool => auth()->user()?->can('cancel', $record) ?? false)
                ->action(function (Model $record): void {
                    try {
                        app(ShipmentOperations::class)->cancel((string) $record->getKey());
                        $record->refresh();

                        Notification::make()
                            ->title('Shipment Cancelled')
                            ->success()
                            ->send();
                    } catch (Exception $e) {
                        report($e);

                        Notification::make()
                            ->title('Cancel Failed')
                            ->body('The operation failed. Please check the logs.')
                            ->danger()
                            ->send();
                    }
                }),

            PrintLabelAction::make(),
        ];
    }
}
