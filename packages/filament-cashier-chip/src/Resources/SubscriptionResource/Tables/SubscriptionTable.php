<?php

declare(strict_types=1);

namespace AIArmada\FilamentCashierChip\Resources\SubscriptionResource\Tables;

use AIArmada\CashierChip\Enums\SubscriptionStatus;
use AIArmada\CashierChip\Features\Subscriptions\Api\SubscriptionsApi;
use AIArmada\FilamentCashierChip\Support\FormatsSubscriptionStatus;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Filament\Actions\ViewAction;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class SubscriptionTable
{
    use FormatsSubscriptionStatus;

    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('type')
                    ->label('Subscription Type')
                    ->searchable()
                    ->sortable()
                    ->weight(FontWeight::SemiBold),

                TextColumn::make('customer.name')
                    ->label('Customer')
                    ->searchable()
                    ->sortable()
                    ->placeholder('—'),

                TextColumn::make('chip_price')
                    ->label('Price')
                    ->badge()
                    ->color('primary')
                    ->searchable()
                    ->placeholder('Multiple'),

                TextColumn::make('quantity')
                    ->label('Qty')
                    ->numeric()
                    ->sortable()
                    ->placeholder('—'),

                TextColumn::make('chip_status')
                    ->label('Status')
                    ->badge()
                    ->color(fn (Model $record): string => self::getStatusColor(self::statusValue($record)))
                    ->formatStateUsing(fn (SubscriptionStatus | string | null $state): string => self::formatStatus($state)),

                IconColumn::make('on_trial')
                    ->label('Trial')
                    ->boolean()
                    ->trueIcon('heroicon-o-clock')
                    ->falseIcon('heroicon-o-x-mark')
                    ->trueColor('warning')
                    ->falseColor('gray')
                    ->getStateUsing(fn (Model $record): bool => app(SubscriptionsApi::class)->subscriptionOnTrial(self::dateValue($record, 'trial_ends_at'))),

                TextColumn::make('trial_ends_at')
                    ->label('Trial Ends')
                    ->dateTime(config('filament-cashier-chip.tables.date_format', 'Y-m-d H:i:s'))
                    ->sortable()
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('next_billing_at')
                    ->label('Next Billing')
                    ->dateTime(config('filament-cashier-chip.tables.date_format', 'Y-m-d H:i:s'))
                    ->sortable()
                    ->placeholder('—'),

                TextColumn::make('ends_at')
                    ->label('Ends At')
                    ->dateTime(config('filament-cashier-chip.tables.date_format', 'Y-m-d H:i:s'))
                    ->sortable()
                    ->placeholder('—')
                    ->color(fn (Model $record): string => app(SubscriptionsApi::class)->subscriptionOnGracePeriod(self::dateValue($record, 'ends_at')) ? 'warning' : 'danger'),

                TextColumn::make('canceled_at')
                    ->label('Canceled At')
                    ->dateTime(config('filament-cashier-chip.tables.date_format', 'Y-m-d H:i:s'))
                    ->sortable()
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('paused_at')
                    ->label('Paused At')
                    ->dateTime(config('filament-cashier-chip.tables.date_format', 'Y-m-d H:i:s'))
                    ->sortable()
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('past_due_at')
                    ->label('Past Due At')
                    ->dateTime(config('filament-cashier-chip.tables.date_format', 'Y-m-d H:i:s'))
                    ->sortable()
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('trial_started_at')
                    ->label('Trial Started')
                    ->dateTime(config('filament-cashier-chip.tables.date_format', 'Y-m-d H:i:s'))
                    ->sortable()
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('renewed_at')
                    ->label('Last Renewed')
                    ->dateTime(config('filament-cashier-chip.tables.date_format', 'Y-m-d H:i:s'))
                    ->sortable()
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('billing_interval')
                    ->label('Interval')
                    ->badge()
                    ->color('gray')
                    ->formatStateUsing(fn (?string $state, Model $record): string => self::formatInterval($state, self::intValue($record, 'billing_interval_count'))),

                TextColumn::make('created_at')
                    ->label('Created')
                    ->dateTime(config('filament-cashier-chip.tables.date_format', 'Y-m-d H:i:s'))
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('chip_status')
                    ->label('Status')
                    ->options([
                        SubscriptionStatus::Active->value => 'Active',
                        SubscriptionStatus::Trialing->value => 'Trialing',
                        SubscriptionStatus::Canceled->value => 'Canceled',
                        SubscriptionStatus::PastDue->value => 'Past Due',
                        SubscriptionStatus::Paused->value => 'Paused',
                        SubscriptionStatus::Incomplete->value => 'Incomplete',
                        SubscriptionStatus::Unpaid->value => 'Unpaid',
                    ]),

                TernaryFilter::make('on_trial')
                    ->label('Trial Status')
                    ->placeholder('All')
                    ->trueLabel('On Trial')
                    ->falseLabel('Not On Trial')
                    ->queries(
                        true: fn (Builder $query): Builder => $query->whereNotNull('trial_ends_at')->where('trial_ends_at', '>', CarbonImmutable::now()),
                        false: fn (Builder $query): Builder => $query->where(function (Builder $q): void {
                            $q->whereNull('trial_ends_at')->orWhere('trial_ends_at', '<=', CarbonImmutable::now());
                        }),
                    ),

                TernaryFilter::make('canceled')
                    ->label('Canceled')
                    ->placeholder('All')
                    ->trueLabel('Canceled')
                    ->falseLabel('Active')
                    ->queries(
                        true: fn (Builder $query): Builder => $query->whereNotNull('ends_at'),
                        false: fn (Builder $query): Builder => $query->whereNull('ends_at'),
                    ),

                Filter::make('on_grace_period')
                    ->label('On Grace Period')
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->whereNotNull('ends_at')->where('ends_at', '>', CarbonImmutable::now())),

                Filter::make('past_due')
                    ->label('Past Due')
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->where('chip_status', SubscriptionStatus::PastDue->value)),
            ], layout: FiltersLayout::AboveContentCollapsible)
            ->actions([
                ViewAction::make()
                    ->icon('heroicon-o-eye'),
            ])
            ->bulkActions([])
            ->defaultSort('created_at', 'desc')
            ->paginated([25, 50, 100])
            ->poll(config('filament-cashier-chip.tables.polling_interval', '45s'));
    }

    private static function statusValue(Model $record): SubscriptionStatus | string | null
    {
        $status = $record->getAttribute('chip_status');

        return $status instanceof SubscriptionStatus || is_string($status) ? $status : null;
    }

    private static function dateValue(Model $record, string $attribute): ?CarbonImmutable
    {
        $value = $record->getAttribute($attribute);

        if ($value instanceof CarbonImmutable) {
            return $value;
        }

        return $value instanceof DateTimeInterface ? CarbonImmutable::instance($value) : null;
    }

    private static function intValue(Model $record, string $attribute): ?int
    {
        $value = $record->getAttribute($attribute);

        return is_int($value) ? $value : null;
    }
}
