<?php

declare(strict_types=1);

namespace AIArmada\FilamentShipping\Resources\ShipmentResource\Tables;

use AIArmada\FilamentShipping\Actions;
use AIArmada\FilamentShipping\Resources\ShipmentResource;
use AIArmada\FilamentShipping\Support\StatusValue;
use AIArmada\Shipping\Features\Shipments\Api\ShipmentsApi;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

final class ShipmentsTable
{
    public static function configure(Table $table): Table
    {
        $weightUnit = (string) config('shipping.defaults.weight_unit', 'g');

        return $table
            ->columns([
                TextColumn::make('reference')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('carrier_code')
                    ->label('Carrier')
                    ->badge()
                    ->searchable(),

                TextColumn::make('tracking_number')
                    ->searchable()
                    ->copyable()
                    ->copyMessage('Tracking number copied'),

                TextColumn::make('status')
                    ->badge()
                    ->color(fn (mixed $state): string => app(ShipmentsApi::class)->statusColor(StatusValue::from($state)))
                    ->icon(fn (mixed $state): string => app(ShipmentsApi::class)->statusIcon(StatusValue::from($state))),

                TextColumn::make('total_weight')
                    ->label('Weight')
                    ->formatStateUsing(fn ($state) => $state === null
                        ? '-'
                        : ($weightUnit === 'kg'
                            ? number_format($state / 1000, 2) . ' kg'
                            : number_format($state) . ' g'))
                    ->sortable(),

                TextColumn::make('shipping_cost')
                    ->label('Cost')
                    ->money(fn (Model $record): string => is_string($record->getAttribute('currency')) && $record->getAttribute('currency') !== '' ? $record->getAttribute('currency') : (string) config('shipping.defaults.currency', 'MYR'), divideBy: 100)
                    ->sortable(),

                TextColumn::make('shipped_at')
                    ->dateTime()
                    ->sortable(),

                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options(fn (): array => app(ShipmentsApi::class)->statusOptions()),

                SelectFilter::make('carrier_code')
                    ->label('Carrier')
                    ->options(fn () => ShipmentResource::getCarrierOptions()),
            ])
            ->actions([
                ViewAction::make(),
                EditAction::make(),
                Actions\ShipAction::make(),
                Actions\PrintLabelAction::make(),
                Actions\CancelShipmentAction::make(),
                Actions\SyncTrackingAction::make(),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    Actions\ShipAction::bulkAction(),
                    Actions\PrintLabelAction::bulkAction(),
                    Actions\CancelShipmentAction::bulkAction(),
                    Actions\SyncTrackingAction::bulkAction(),
                ]),
            ])
            ->defaultSort('created_at', 'desc');
    }
}
