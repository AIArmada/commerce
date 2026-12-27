<?php

declare(strict_types=1);

namespace AIArmada\FilamentOrders\Resources\OrderResource\Tables;

use AIArmada\CommerceSupport\Support\MoneyFormatter;
use AIArmada\FilamentOrders\Resources\OrderResource;
use AIArmada\Orders\Contracts\OrderAdministration;
use AIArmada\Orders\Models\Order;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

class OrdersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('order_number')
                    ->label('Order #')
                    ->searchable()
                    ->sortable()
                    ->copyable()
                    ->weight('bold'),

                Tables\Columns\TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn ($state) => $state?->label() ?? 'Unknown')
                    ->color(fn ($state) => match ($state?->color() ?? 'gray') {
                        'success' => 'success',
                        'warning' => 'warning',
                        'danger' => 'danger',
                        'info' => 'info',
                        'primary' => 'primary',
                        default => 'gray',
                    })
                    ->icon(fn ($state) => $state?->icon() ?? 'heroicon-o-question-mark-circle'),

                Tables\Columns\TextColumn::make('customer_name')
                    ->label('Customer')
                    ->state(fn (Order $record): ?string => $record->customerDisplayName())
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereCustomerNameMatches($search))
                    ->placeholder('Guest'),

                Tables\Columns\TextColumn::make('items_count')
                    ->label('Items')
                    ->counts('items')
                    ->sortable(),

                Tables\Columns\TextColumn::make('grand_total')
                    ->label('Total')
                    ->formatStateUsing(fn (int $state, Order $record): string => MoneyFormatter::formatMinor($state, $record->currency))
                    ->sortable()
                    ->alignEnd(),

                Tables\Columns\TextColumn::make('paid_at')
                    ->label('Paid')
                    ->dateTime('d M Y H:i')
                    ->placeholder('Not paid')
                    ->sortable(),

                Tables\Columns\TextColumn::make('created_at')
                    ->label('Created')
                    ->dateTime('d M Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->options(OrderResource::getStatusOptions())
                    ->multiple(),

                Tables\Filters\Filter::make('paid')
                    ->label('Paid Orders')
                    ->query(fn (Builder $query) => $query->whereNotNull('paid_at')),

                Tables\Filters\Filter::make('unpaid')
                    ->label('Unpaid Orders')
                    ->query(fn (Builder $query) => $query->whereNull('paid_at')->where('grand_total', '>', 0)),

                Tables\Filters\Filter::make('created_at')
                    ->form([
                        Forms\Components\DatePicker::make('from')
                            ->label('From'),
                        Forms\Components\DatePicker::make('until')
                            ->label('Until'),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when(
                                $data['from'],
                                fn (Builder $query, $date) => $query->where('created_at', '>=', CarbonImmutable::parse($date)->startOfDay())
                            )
                            ->when(
                                $data['until'],
                                fn (Builder $query, $date) => $query->where('created_at', '<', CarbonImmutable::parse($date)->addDay()->startOfDay())
                            );
                    }),
            ])
            ->actions([
                ViewAction::make(),
                EditAction::make(),
                Action::make('download_invoice')
                    ->label('Invoice')
                    ->icon('heroicon-o-document-arrow-down')
                    ->url(fn (Order $record) => route('filament-orders.invoice.download', $record))
                    ->openUrlInNewTab()
                    ->visible(fn (Order $record) => (bool) config('filament-orders.features.enable_invoice_download', true) && $record->isPaid()),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->authorizeIndividualRecords('delete')
                        ->action(fn (Collection $records) => app(OrderAdministration::class)->deleteDrafts(array_values(array_map('strval', $records->modelKeys())))),
                ]),
            ]);
    }
}
