<?php

declare(strict_types=1);

namespace AIArmada\FilamentShipping\Resources\ReturnAuthorizationResource\Tables;

use AIArmada\FilamentShipping\Actions\ApproveReturnAction;
use AIArmada\FilamentShipping\Actions\RejectReturnAction;
use AIArmada\FilamentShipping\Support\StatusValue;
use AIArmada\Shipping\Enums\ReturnReason;
use AIArmada\Shipping\Features\Returns\Api\ReturnsApi;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

final class ReturnAuthorizationsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('rma_number')
                    ->label('RMA #')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('order_reference')
                    ->searchable(),

                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (mixed $state): string => app(ReturnsApi::class)->statusLabel(StatusValue::from($state)))
                    ->color(fn (mixed $state): string => app(ReturnsApi::class)->statusColor(StatusValue::from($state))),

                TextColumn::make('type')
                    ->badge(),

                TextColumn::make('reason')
                    ->formatStateUsing(fn ($state) => ReturnReason::tryFrom($state)?->getLabel() ?? $state),

                TextColumn::make('items_count')
                    ->label('Items')
                    ->counts('items'),

                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options(fn (): array => app(ReturnsApi::class)->statusOptions()),

                SelectFilter::make('type')
                    ->options([
                        'refund' => 'Refund',
                        'exchange' => 'Exchange',
                        'store_credit' => 'Store Credit',
                    ]),
            ])
            ->actions([
                ViewAction::make(),
                EditAction::make()
                    ->visible(fn (Model $record): bool => ! app(ReturnsApi::class)->isPackageReturn($record->getAttributes())),
                ApproveReturnAction::make(),
                RejectReturnAction::make(),
            ])
            ->bulkActions([])
            ->defaultSort('created_at', 'desc');
    }
}
