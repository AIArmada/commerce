<?php

declare(strict_types=1);

namespace AIArmada\FilamentCashierChip\Resources\SubscriptionResource\Pages;

use AIArmada\CashierChip\Features\Subscriptions\Api\SubscriptionsApi;
use AIArmada\FilamentCashierChip\Resources\SubscriptionResource;
use BackedEnum;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use Override;

final class ViewSubscription extends ViewRecord
{
    protected static string $resource = SubscriptionResource::class;

    #[Override]
    public function getTitle(): string
    {
        return sprintf('Subscription: %s', (string) $this->getRecord()->getAttribute('type'));
    }

    public function getHeadingIcon(): Heroicon
    {
        return Heroicon::OutlinedCreditCard;
    }

    private function recordDate(string $attribute): ?CarbonImmutable
    {
        return self::dateValue($this->getRecord(), $attribute);
    }

    private function recordStatus(): ?string
    {
        return self::statusValue($this->getRecord());
    }

    private static function dateValue(Model $record, string $attribute): ?CarbonImmutable
    {
        $value = $record->getAttribute($attribute);

        if ($value instanceof CarbonImmutable) {
            return $value;
        }

        return $value instanceof DateTimeInterface ? CarbonImmutable::instance($value) : null;
    }

    private static function statusValue(Model $record): ?string
    {
        $status = $record->getAttribute('chip_status');

        if ($status instanceof BackedEnum) {
            return (string) $status->value;
        }

        return is_string($status) ? $status : null;
    }

    #[Override]
    protected function getHeaderActions(): array
    {
        return [
            ActionGroup::make([
                Action::make('cancel')
                    ->authorize(fn (): bool => SubscriptionResource::canEdit($this->getRecord()))
                    ->label('Cancel at Period End')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading('Cancel Subscription')
                    ->modalDescription('This will cancel the subscription at the end of the current billing period. The customer will retain access until then.')
                    ->visible(fn (): bool => ! app(SubscriptionsApi::class)->subscriptionCanceled($this->recordDate('ends_at')))
                    ->action(function (): void {
                        if (app(SubscriptionsApi::class)->subscriptionCanceled($this->recordDate('ends_at'))) {
                            return;
                        }

                        $result = app(SubscriptionsApi::class)->cancelSubscription((string) $this->getRecord()->getKey());

                        Notification::make()
                            ->title('Subscription Canceled')
                            ->body('The subscription will end at ' . ($result->ends_at ?? throw new LogicException('Canceled subscription has no end date.'))->format('Y-m-d H:i'))
                            ->success()
                            ->send();

                        $this->refreshFormData(['ends_at', 'chip_status']);
                    }),

                Action::make('cancel_now')

                    ->authorize(fn (): bool => SubscriptionResource::canEdit($this->getRecord()))
                    ->label('Cancel Immediately')
                    ->icon('heroicon-o-x-mark')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading('Cancel Subscription Immediately')
                    ->modalDescription('This will immediately cancel the subscription. The customer will lose access right away.')
                    ->visible(fn (): bool => ! app(SubscriptionsApi::class)->subscriptionEnded($this->recordDate('ends_at')))
                    ->action(function (): void {
                        if (app(SubscriptionsApi::class)->subscriptionEnded($this->recordDate('ends_at'))) {
                            return;
                        }

                        app(SubscriptionsApi::class)->cancelSubscriptionNow((string) $this->getRecord()->getKey());

                        Notification::make()
                            ->title('Subscription Canceled Immediately')
                            ->body('The subscription has been canceled.')
                            ->success()
                            ->send();

                        $this->refreshFormData(['ends_at', 'chip_status']);
                    }),

                Action::make('resume')

                    ->authorize(fn (): bool => SubscriptionResource::canEdit($this->getRecord()))
                    ->label('Resume Subscription')
                    ->icon('heroicon-o-play')
                    ->color('success')
                    ->requiresConfirmation()
                    ->modalHeading('Resume Subscription')
                    ->modalDescription('This will resume the subscription if it is within its grace period.')
                    ->visible(fn (): bool => app(SubscriptionsApi::class)->subscriptionOnGracePeriod($this->recordDate('ends_at')))
                    ->action(function (): void {
                        if (! app(SubscriptionsApi::class)->subscriptionOnGracePeriod($this->recordDate('ends_at'))) {
                            return;
                        }

                        app(SubscriptionsApi::class)->resumeSubscription((string) $this->getRecord()->getKey());

                        Notification::make()
                            ->title('Subscription Resumed')
                            ->body('The subscription is now active again.')
                            ->success()
                            ->send();

                        $this->refreshFormData(['ends_at', 'chip_status']);
                    }),

                Action::make('pause')

                    ->authorize(fn (): bool => SubscriptionResource::canEdit($this->getRecord()))
                    ->label('Pause Subscription')
                    ->icon('heroicon-o-pause')
                    ->color('warning')
                    ->requiresConfirmation()
                    ->visible(function (): bool {
                        $api = app(SubscriptionsApi::class);

                        return ! $api->subscriptionPaused($this->recordStatus())
                            && $api->subscriptionActive($this->recordStatus(), $this->recordDate('ends_at'));
                    })
                    ->action(function (): void {
                        $api = app(SubscriptionsApi::class);

                        if ($api->subscriptionPaused($this->recordStatus())
                            || ! $api->subscriptionActive($this->recordStatus(), $this->recordDate('ends_at'))) {
                            return;
                        }

                        $api->pauseSubscription((string) $this->getRecord()->getKey());

                        Notification::make()
                            ->title('Subscription Paused')
                            ->body('The subscription has been paused.')
                            ->success()
                            ->send();

                        $this->refreshFormData(['chip_status']);
                    }),

                Action::make('unpause')

                    ->authorize(fn (): bool => SubscriptionResource::canEdit($this->getRecord()))
                    ->label('Unpause Subscription')
                    ->icon('heroicon-o-play')
                    ->color('success')
                    ->requiresConfirmation()
                    ->visible(fn (): bool => app(SubscriptionsApi::class)->subscriptionPaused($this->recordStatus()))
                    ->action(function (): void {
                        if (! app(SubscriptionsApi::class)->subscriptionPaused($this->recordStatus())) {
                            return;
                        }

                        app(SubscriptionsApi::class)->unpauseSubscription((string) $this->getRecord()->getKey());

                        Notification::make()
                            ->title('Subscription Unpaused')
                            ->body('The subscription is now active.')
                            ->success()
                            ->send();

                        $this->refreshFormData(['chip_status']);
                    }),
            ])->label('Subscription Actions'),

            Action::make('extend_trial')

                ->authorize(fn (): bool => SubscriptionResource::canEdit($this->getRecord()))
                ->label('Extend Trial')
                ->icon('heroicon-o-clock')
                ->color('warning')
                ->form([
                    DateTimePicker::make('trial_ends_at')
                        ->label('New Trial End Date')
                        ->required()
                        ->minDate(CarbonImmutable::now())
                        ->default(fn (): CarbonImmutable => CarbonImmutable::now()->addDays(14)),
                ])
                ->visible(fn (): bool => app(SubscriptionsApi::class)->subscriptionOnTrial($this->recordDate('trial_ends_at'))
                    || $this->getRecord()->getAttribute('trial_ends_at') === null)
                ->action(function (array $data): void {
                    $result = app(SubscriptionsApi::class)->extendSubscriptionTrial(
                        (string) $this->getRecord()->getKey(),
                        CarbonImmutable::parse($data['trial_ends_at']),
                    );

                    Notification::make()
                        ->title('Trial Extended')
                        ->body('The trial has been extended to ' . ($result->trial_ends_at ?? throw new LogicException('Extended trial has no end date.'))->format('Y-m-d H:i'))
                        ->success()
                        ->send();

                    $this->refreshFormData(['trial_ends_at']);
                }),

            Action::make('end_trial')

                ->authorize(fn (): bool => SubscriptionResource::canEdit($this->getRecord()))
                ->label('End Trial Now')
                ->icon('heroicon-o-stop')
                ->color('danger')
                ->requiresConfirmation()
                ->modalHeading('End Trial Period')
                ->modalDescription('This will immediately end the trial period and convert the subscription to a paid subscription.')
                ->visible(fn (): bool => app(SubscriptionsApi::class)->subscriptionOnTrial($this->recordDate('trial_ends_at')))
                ->action(function (): void {
                    app(SubscriptionsApi::class)->endSubscriptionTrial((string) $this->getRecord()->getKey());

                    Notification::make()
                        ->title('Trial Ended')
                        ->body('The trial has been ended and the subscription is now active.')
                        ->success()
                        ->send();

                    $this->refreshFormData(['trial_ends_at', 'chip_status']);
                }),

            Action::make('swap_plan')

                ->authorize(fn (): bool => SubscriptionResource::canEdit($this->getRecord()))
                ->label('Swap Plan')
                ->icon('heroicon-o-arrows-right-left')
                ->color('info')
                ->form([
                    TextInput::make('price')
                        ->label('New Price ID')
                        ->required()
                        ->placeholder('price_...')
                        ->helperText('Enter the Chip price ID for the new plan'),
                ])
                ->visible(function (): bool {
                    $api = app(SubscriptionsApi::class);

                    return $api->subscriptionActive($this->recordStatus(), $this->recordDate('ends_at'))
                        || $api->subscriptionOnTrial($this->recordDate('trial_ends_at'));
                })
                ->action(function (array $data): void {
                    $api = app(SubscriptionsApi::class);

                    if (! $api->subscriptionActive($this->recordStatus(), $this->recordDate('ends_at'))
                        && ! $api->subscriptionOnTrial($this->recordDate('trial_ends_at'))) {
                        return;
                    }

                    $api->swapSubscriptionPlan((string) $this->getRecord()->getKey(), (string) $data['price']);

                    Notification::make()
                        ->title('Plan Swapped')
                        ->body('The subscription has been swapped to the new plan.')
                        ->success()
                        ->send();

                    $this->refreshFormData(['chip_price', 'quantity']);
                }),

            Action::make('update_quantity')

                ->authorize(fn (): bool => SubscriptionResource::canEdit($this->getRecord()))
                ->label('Update Quantity')
                ->icon('heroicon-o-calculator')
                ->form([
                    TextInput::make('quantity')
                        ->label('New Quantity')
                        ->numeric()
                        ->required()
                        ->minValue(1)
                        ->default(fn (): int => (int) ($this->getRecord()->getAttribute('quantity') ?? 1)),
                ])
                ->visible(function (): bool {
                    $chipPrice = $this->getRecord()->getAttribute('chip_price');

                    return app(SubscriptionsApi::class)->subscriptionHasSinglePrice(is_string($chipPrice) ? $chipPrice : null);
                })
                ->action(function (array $data): void {
                    $chipPrice = $this->getRecord()->getAttribute('chip_price');

                    if (! app(SubscriptionsApi::class)->subscriptionHasSinglePrice(is_string($chipPrice) ? $chipPrice : null)) {
                        return;
                    }

                    app(SubscriptionsApi::class)->updateSubscriptionQuantity((string) $this->getRecord()->getKey(), (int) $data['quantity']);

                    Notification::make()
                        ->title('Quantity Updated')
                        ->body('The subscription quantity has been updated to ' . $data['quantity'])
                        ->success()
                        ->send();

                    $this->refreshFormData(['quantity']);
                }),

            Action::make('sync_status')

                ->authorize(fn (): bool => SubscriptionResource::canEdit($this->getRecord()))
                ->label('Sync Status')
                ->icon('heroicon-o-arrow-path')
                ->action(function (): void {
                    app(SubscriptionsApi::class)->syncSubscriptionChipStatus((string) $this->getRecord()->getKey());

                    Notification::make()
                        ->title('Status Synced')
                        ->body('The subscription status has been recalculated.')
                        ->success()
                        ->send();

                    $this->refreshFormData(['chip_status']);
                }),
        ];
    }
}
