<?php

declare(strict_types=1);

namespace AIArmada\FilamentShipping\Resources\ShippingRateResource\Tables;

use AIArmada\FilamentShipping\Actions\DeleteRateConfigurationBulkAction;
use AIArmada\FilamentShipping\Support\OwnerScopedQuery;
use AIArmada\Shipping\Features\Rates\Api\RatesApi;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class ShippingRatesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('zone.name')
                    ->label('Zone')
                    ->sortable()
                    ->searchable(),

                TextColumn::make('name')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('method_code')
                    ->badge()
                    ->searchable(),

                TextColumn::make('carrier_code')
                    ->badge()
                    ->color('info')
                    ->placeholder('All'),

                TextColumn::make('calculation_type')
                    ->badge()
                    ->color(fn (string $state) => match ($state) {
                        'flat' => 'success',
                        'per_kg' => 'info',
                        'per_item' => 'warning',
                        'percentage' => 'primary',
                        'table' => 'gray',
                        default => 'gray',
                    }),

                TextColumn::make('base_rate')
                    ->formatStateUsing(fn (mixed $state): string => app(RatesApi::class)->formattedBaseRate((int) $state))
                    ->sortable(),

                TextColumn::make('delivery_estimate')
                    ->label('Delivery')
                    ->getStateUsing(fn (Model $record): ?string => app(RatesApi::class)->deliveryEstimate(
                        is_numeric($record->getAttribute('estimated_days_min')) ? (int) $record->getAttribute('estimated_days_min') : null,
                        is_numeric($record->getAttribute('estimated_days_max')) ? (int) $record->getAttribute('estimated_days_max') : null,
                    ))
                    ->placeholder('-'),

                IconColumn::make('active')
                    ->boolean(),
            ])
            ->filters([
                SelectFilter::make('zone_id')
                    ->label('Zone')
                    ->relationship('zone', 'name', fn (Builder $query): Builder => OwnerScopedQuery::apply($query)),

                SelectFilter::make('calculation_type')
                    ->options([
                        'flat' => 'Flat Rate',
                        'per_kg' => 'Per Kilogram',
                        'per_item' => 'Per Item',
                        'percentage' => 'Percentage',
                        'table' => 'Table Based',
                    ]),

                SelectFilter::make('carrier_code')
                    ->options([
                        'jnt' => 'J&T Express',
                        'flat_rate' => 'Flat Rate',
                        'manual' => 'Manual',
                    ]),

                TernaryFilter::make('active'),
            ])
            ->actions([
                EditAction::make(),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    DeleteRateConfigurationBulkAction::make(),
                ]),
            ])
            ->defaultSort('zone.name');
    }
}
