<?php

declare(strict_types=1);

namespace AIArmada\FilamentCashierChip\Resources\SubscriptionResource\RelationManagers;

use AIArmada\CashierChip\Features\Subscriptions\Api\SubscriptionsApi;
use AIArmada\CommerceSupport\Filament\Concerns\VerifiesRelationManagerOwnerContext;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

final class SubscriptionItemsRelationManager extends RelationManager
{
    use VerifiesRelationManagerOwnerContext;

    protected static string $relationship = 'items';

    protected static ?string $recordTitleAttribute = 'chip_price';

    protected static ?string $title = 'Subscription Items';

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('chip_id')
                    ->label('Item ID')
                    ->copyable()
                    ->searchable(),

                TextColumn::make('chip_product')
                    ->label('Product')
                    ->badge()
                    ->color('primary')
                    ->placeholder('—')
                    ->searchable(),

                TextColumn::make('chip_price')
                    ->label('Price')
                    ->badge()
                    ->color('success')
                    ->searchable(),

                TextColumn::make('quantity')
                    ->label('Quantity')
                    ->numeric()
                    ->sortable(),

                TextColumn::make('unit_amount')
                    ->label('Unit Amount')
                    ->formatStateUsing(fn (?int $state): ?string => $state !== null ? self::formatAmount($state) : null)
                    ->placeholder('—'),

                TextColumn::make('total_amount')
                    ->label('Total')
                    ->formatStateUsing(fn (Model $record): string => self::formatAmount(app(SubscriptionsApi::class)->subscriptionItemTotalAmount(self::intValue($record, 'unit_amount'), self::intValue($record, 'quantity'))))
                    ->weight('semibold'),

                TextColumn::make('created_at')
                    ->label('Created')
                    ->dateTime(config('filament-cashier-chip.tables.date_format', 'Y-m-d H:i:s'))
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->headerActions([])
            ->actions([
                Action::make('increment')
                    ->label('Increment')
                    ->icon('heroicon-o-plus')
                    ->color('success')
                    ->requiresConfirmation()
                    ->action(function (Model $record): void {
                        app(SubscriptionsApi::class)->incrementSubscriptionItemQuantity((string) $record->getKey());
                        $record->refresh();

                        Notification::make()
                            ->title('Quantity Incremented')
                            ->body('Quantity increased to ' . self::intValue($record, 'quantity'))
                            ->success()
                            ->send();
                    }),

                Action::make('decrement')
                    ->label('Decrement')
                    ->icon('heroicon-o-minus')
                    ->color('warning')
                    ->requiresConfirmation()
                    ->visible(fn (Model $record): bool => (self::intValue($record, 'quantity') ?? 1) > 1)
                    ->action(function (Model $record): void {
                        app(SubscriptionsApi::class)->decrementSubscriptionItemQuantity((string) $record->getKey());
                        $record->refresh();

                        Notification::make()
                            ->title('Quantity Decremented')
                            ->body('Quantity decreased to ' . self::intValue($record, 'quantity'))
                            ->success()
                            ->send();
                    }),

                Action::make('update_quantity')
                    ->label('Set Quantity')
                    ->icon('heroicon-o-calculator')
                    ->form([
                        TextInput::make('quantity')
                            ->label('New Quantity')
                            ->numeric()
                            ->required()
                            ->minValue(1)
                            ->maxValue(1000000)
                            ->default(fn (Model $record): int => self::intValue($record, 'quantity') ?? 1),
                    ])
                    ->action(function (Model $record, array $data): void {
                        app(SubscriptionsApi::class)->updateSubscriptionItemQuantity((string) $record->getKey(), (int) $data['quantity']);
                        $record->refresh();

                        Notification::make()
                            ->title('Quantity Updated')
                            ->body('Quantity set to ' . self::intValue($record, 'quantity'))
                            ->success()
                            ->send();
                    }),

                Action::make('swap_price')
                    ->label('Swap Price')
                    ->icon('heroicon-o-arrows-right-left')
                    ->form([
                        TextInput::make('price')
                            ->label('New Price ID')
                            ->required()
                            ->maxLength(255)
                            ->placeholder('price_xxx'),

                        TextInput::make('unit_amount')
                            ->label('Unit Amount (cents)')
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(99999999999)
                            ->placeholder('Optional'),
                    ])
                    ->action(function (Model $record, array $data): void {
                        $options = [];
                        if (array_key_exists('unit_amount', $data) && $data['unit_amount'] !== null) {
                            $options['unit_amount'] = (int) $data['unit_amount'];
                        }

                        app(SubscriptionsApi::class)->swapSubscriptionItemPrice((string) $record->getKey(), (string) $data['price'], $options);

                        Notification::make()
                            ->title('Price Swapped')
                            ->body("Item switched to price: {$data['price']}")
                            ->success()
                            ->send();
                    }),
            ])
            ->bulkActions([])
            ->emptyStateHeading('No Subscription Items')
            ->emptyStateDescription('This subscription has no items configured.');
    }

    private static function formatAmount(int $amount): string
    {
        $currency = config('cashier-chip.currency', 'MYR');
        $precision = (int) config('filament-cashier-chip.tables.amount_precision', 2);

        return mb_strtoupper($currency) . ' ' . MoneyFormatter::decimalFromMinor($amount, $currency, $precision);
    }

    private static function intValue(Model $record, string $attribute): ?int
    {
        $value = $record->getAttribute($attribute);

        return is_int($value) ? $value : null;
    }
}
