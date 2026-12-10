<?php

declare(strict_types=1);

namespace AIArmada\FilamentCashierChip\Resources\CustomerResource\RelationManagers;

use AIArmada\CashierChip\Enums\SubscriptionStatus;
use AIArmada\CashierChip\Features\Subscriptions\Api\SubscriptionsApi;
use AIArmada\CommerceSupport\Filament\Concerns\VerifiesRelationManagerOwnerContext;
use AIArmada\FilamentCashierChip\Resources\SubscriptionResource;
use AIArmada\FilamentCashierChip\Support\FormatsSubscriptionStatus;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

final class SubscriptionsRelationManager extends RelationManager
{
    use FormatsSubscriptionStatus;
    use VerifiesRelationManagerOwnerContext;

    protected static string $relationship = 'subscriptions';

    protected static ?string $recordTitleAttribute = 'type';

    protected static ?string $title = 'Subscriptions';

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('type')
                    ->label('Type')
                    ->searchable()
                    ->weight(FontWeight::SemiBold),

                TextColumn::make('chip_price')
                    ->label('Price')
                    ->badge()
                    ->color('primary')
                    ->placeholder('Multiple'),

                TextColumn::make('chip_status')
                    ->label('Status')
                    ->badge()
                    ->color(fn (Model $record): string => self::getStatusColor(self::statusValue($record))),

                IconColumn::make('on_trial')
                    ->label('Trial')
                    ->boolean()
                    ->trueIcon('heroicon-o-clock')
                    ->falseIcon('heroicon-o-x-mark')
                    ->trueColor('warning')
                    ->falseColor('gray')
                    ->getStateUsing(fn (Model $record): bool => app(SubscriptionsApi::class)->subscriptionOnTrial(self::dateValue($record, 'trial_ends_at'))),

                TextColumn::make('next_billing_at')
                    ->label('Next Billing')
                    ->dateTime(config('filament-cashier-chip.tables.date_format', 'Y-m-d H:i:s'))
                    ->placeholder('—'),

                TextColumn::make('ends_at')
                    ->label('Ends At')
                    ->dateTime(config('filament-cashier-chip.tables.date_format', 'Y-m-d H:i:s'))
                    ->placeholder('—')
                    ->color(fn (Model $record): string => app(SubscriptionsApi::class)->subscriptionOnGracePeriod(self::dateValue($record, 'ends_at')) ? 'warning' : 'danger'),

                TextColumn::make('created_at')
                    ->label('Created')
                    ->dateTime(config('filament-cashier-chip.tables.date_format', 'Y-m-d H:i:s'))
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->headerActions([])
            ->actions([
                ViewAction::make()
                    ->url(fn (Model $record): string => SubscriptionResource::getUrl('view', ['record' => $record])),

                Action::make('cancel')
                    ->label('Cancel')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(fn (Model $record): bool => ! app(SubscriptionsApi::class)->subscriptionCanceled(self::dateValue($record, 'ends_at')))
                    ->action(function (Model $record): void {
                        app(SubscriptionsApi::class)->cancelSubscription((string) $record->getKey());

                        Notification::make()
                            ->title('Subscription Canceled')
                            ->success()
                            ->send();
                    }),

                Action::make('resume')
                    ->label('Resume')
                    ->icon('heroicon-o-play')
                    ->color('success')
                    ->requiresConfirmation()
                    ->visible(fn (Model $record): bool => app(SubscriptionsApi::class)->subscriptionOnGracePeriod(self::dateValue($record, 'ends_at')))
                    ->action(function (Model $record): void {
                        app(SubscriptionsApi::class)->resumeSubscription((string) $record->getKey());

                        Notification::make()
                            ->title('Subscription Resumed')
                            ->success()
                            ->send();
                    }),
            ])
            ->bulkActions([])
            ->emptyStateHeading('No Subscriptions')
            ->emptyStateDescription('This customer has no subscriptions yet.');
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
}
