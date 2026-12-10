<?php

declare(strict_types=1);

namespace AIArmada\FilamentCashierChip\Resources\SubscriptionResource\Schemas;

use AIArmada\CashierChip\Enums\SubscriptionStatus;
use AIArmada\CashierChip\Features\Subscriptions\Api\SubscriptionsApi;
use AIArmada\FilamentCashierChip\Support\FormatsSubscriptionStatus;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;

final class SubscriptionInfolist
{
    use FormatsSubscriptionStatus;

    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Subscription Overview')
                ->icon(Heroicon::OutlinedCreditCard)
                ->schema([
                    Grid::make(4)
                        ->schema([
                            TextEntry::make('type')
                                ->label('Subscription Type')
                                ->weight(FontWeight::SemiBold)
                                ->icon(Heroicon::OutlinedTag),

                            TextEntry::make('chip_id')
                                ->label('Chip ID')
                                ->copyable()
                                ->placeholder('—'),

                            TextEntry::make('chip_status')
                                ->label('Status')
                                ->badge()
                                ->color(fn (Model $record): string => self::getStatusColor(self::statusValue($record)))
                                ->formatStateUsing(fn (Model $record): string => self::formatStatus(self::statusValue($record))),

                            TextEntry::make('quantity')
                                ->label('Quantity')
                                ->numeric()
                                ->placeholder('—'),
                        ]),
                ]),

            Section::make('Plan Details')
                ->icon(Heroicon::OutlinedRectangleStack)
                ->schema([
                    Grid::make(3)
                        ->schema([
                            TextEntry::make('chip_price')
                                ->label('Price ID')
                                ->badge()
                                ->color('primary')
                                ->placeholder('Multiple Prices'),

                            TextEntry::make('billing_interval')
                                ->label('Billing Interval')
                                ->formatStateUsing(fn (?string $state, Model $record): string => self::formatInterval($state, self::intValue($record, 'billing_interval_count'))),

                            TextEntry::make('recurring_token')
                                ->label('Payment Method')
                                ->copyable()
                                ->placeholder('Default'),
                        ]),
                ]),

            Section::make('Customer')
                ->icon(Heroicon::OutlinedUserCircle)
                ->schema([
                    Grid::make(3)
                        ->schema([
                            TextEntry::make('customer.name')
                                ->label('Name')
                                ->icon(Heroicon::OutlinedUser)
                                ->placeholder('—'),

                            TextEntry::make('customer.email')
                                ->label('Email')
                                ->icon(Heroicon::OutlinedEnvelope)
                                ->copyable()
                                ->placeholder('—'),

                            TextEntry::make('customer_chip_customer_id')
                                ->label('Chip Customer ID')
                                ->getStateUsing(function (Model $record): ?string {
                                    $customer = $record->getRelationValue('customer');

                                    if (! $customer instanceof Model || ! is_callable([$customer, 'chipId'])) {
                                        return null;
                                    }

                                    $chipId = call_user_func([$customer, 'chipId']);

                                    return is_string($chipId) && $chipId !== '' ? $chipId : null;
                                })
                                ->copyable()
                                ->placeholder('Not linked'),
                        ]),
                ]),

            Section::make('Billing Schedule')
                ->icon(Heroicon::OutlinedCalendar)
                ->schema([
                    Grid::make(3)
                        ->schema([
                            TextEntry::make('trial_ends_at')
                                ->label('Trial Ends')
                                ->dateTime(config('filament-cashier-chip.tables.date_format', 'Y-m-d H:i:s'))
                                ->icon(Heroicon::OutlinedClock)
                                ->placeholder('No Trial')
                                ->color(fn (Model $record): ?string => app(SubscriptionsApi::class)->subscriptionOnTrial(self::dateValue($record, 'trial_ends_at')) ? 'warning' : null),

                            TextEntry::make('next_billing_at')
                                ->label('Next Billing')
                                ->dateTime(config('filament-cashier-chip.tables.date_format', 'Y-m-d H:i:s'))
                                ->icon(Heroicon::OutlinedCalendarDays)
                                ->placeholder('—'),

                            TextEntry::make('ends_at')
                                ->label('Ends At')
                                ->dateTime(config('filament-cashier-chip.tables.date_format', 'Y-m-d H:i:s'))
                                ->icon(Heroicon::OutlinedXCircle)
                                ->placeholder('Active')
                                ->color(fn (Model $record): ?string => app(SubscriptionsApi::class)->subscriptionOnGracePeriod(self::dateValue($record, 'ends_at')) ? 'warning' : (app(SubscriptionsApi::class)->subscriptionCanceled(self::dateValue($record, 'ends_at')) ? 'danger' : null)),
                        ]),
                ]),

            Section::make('Discount')
                ->icon(Heroicon::OutlinedGift)
                ->schema([
                    Grid::make(4)
                        ->schema([
                            TextEntry::make('coupon_id')
                                ->label('Coupon Code')
                                ->badge()
                                ->color('success')
                                ->placeholder('No Discount'),

                            TextEntry::make('coupon_discount')
                                ->label('Discount Amount')
                                ->formatStateUsing(fn (?int $state): ?string => $state !== null ? self::formatAmount($state) : null)
                                ->placeholder('—'),

                            TextEntry::make('coupon_duration')
                                ->label('Duration')
                                ->badge()
                                ->color('gray')
                                ->placeholder('—'),

                            TextEntry::make('coupon_applied_at')
                                ->label('Applied At')
                                ->dateTime(config('filament-cashier-chip.tables.date_format', 'Y-m-d H:i:s'))
                                ->placeholder('—'),
                        ]),
                ])
                ->visible(fn (?Model $record): bool => $record !== null && app(SubscriptionsApi::class)->subscriptionHasDiscount(self::stringValue($record, 'coupon_id')))
                ->collapsible(),

            Section::make('Timestamps')
                ->icon(Heroicon::OutlinedClock)
                ->schema([
                    Grid::make(2)
                        ->schema([
                            TextEntry::make('created_at')
                                ->label('Created')
                                ->dateTime(config('filament-cashier-chip.tables.date_format', 'Y-m-d H:i:s')),

                            TextEntry::make('updated_at')
                                ->label('Last Updated')
                                ->dateTime(config('filament-cashier-chip.tables.date_format', 'Y-m-d H:i:s')),
                        ]),
                ])
                ->collapsible()
                ->collapsed(),
        ]);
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

    private static function stringValue(Model $record, string $attribute): ?string
    {
        $value = $record->getAttribute($attribute);

        return is_string($value) ? $value : null;
    }
}
