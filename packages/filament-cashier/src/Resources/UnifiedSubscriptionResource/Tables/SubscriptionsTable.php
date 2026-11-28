<?php

declare(strict_types=1);

namespace AIArmada\FilamentCashier\Resources\UnifiedSubscriptionResource\Tables;

use AIArmada\Cashier\Actions\ChangeCustomerSubscription;
use AIArmada\Cashier\Policies\SubscriptionPolicy;
use AIArmada\Cashier\Queries\FindOwnerSubscription;
use AIArmada\Cashier\Support\GatewayDetector;
use AIArmada\Cashier\Support\SubscriptionStatus;
use AIArmada\Cashier\Support\UnifiedSubscription;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\ViewAction;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

class SubscriptionsTable
{
    public static function configure(Table $table): Table
    {
        $gatewayDetector = app(GatewayDetector::class);

        return $table
            ->columns([
                Tables\Columns\TextColumn::make('userId')
                    ->label(__('filament-cashier::subscriptions.table.user'))
                    ->searchable()
                    ->sortable(),

                Tables\Columns\TextColumn::make('gateway')
                    ->label(__('filament-cashier::subscriptions.table.gateway'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => $gatewayDetector->getLabel($state))
                    ->color(fn (string $state): string => $gatewayDetector->getColor($state))
                    ->icon(fn (string $state): string => $gatewayDetector->getIcon($state)),

                Tables\Columns\TextColumn::make('type')
                    ->label(__('filament-cashier::subscriptions.table.type'))
                    ->searchable(),

                Tables\Columns\TextColumn::make('planId')
                    ->label(__('filament-cashier::subscriptions.table.plan'))
                    ->searchable()
                    ->limit(30),

                Tables\Columns\TextColumn::make('status')
                    ->label(__('filament-cashier::subscriptions.table.status'))
                    ->badge()
                    ->formatStateUsing(fn (SubscriptionStatus $state): string => $state->label())
                    ->color(fn (SubscriptionStatus $state): string => $state->color())
                    ->icon(fn (SubscriptionStatus $state): string => $state->icon()),

                Tables\Columns\TextColumn::make('formattedAmount')
                    ->label(__('filament-cashier::subscriptions.table.amount'))
                    ->getStateUsing(fn (UnifiedSubscription $record): string => $record->formattedAmount()),

                Tables\Columns\TextColumn::make('quantity')
                    ->label(__('filament-cashier::subscriptions.table.quantity'))
                    ->numeric()
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('trialEndsAt')
                    ->label(__('filament-cashier::subscriptions.table.trial_ends_at'))
                    ->date(config('filament-cashier.tables.date_format', 'M d, Y'))
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('nextBillingDate')
                    ->label(__('filament-cashier::subscriptions.table.next_billing'))
                    ->date(config('filament-cashier.tables.date_format', 'M d, Y'))
                    ->placeholder('—'),

                Tables\Columns\TextColumn::make('createdAt')
                    ->label(__('filament-cashier::subscriptions.table.created_at'))
                    ->date(config('filament-cashier.tables.date_format', 'M d, Y'))
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('gateway')
                    ->label(__('filament-cashier::subscriptions.filters.gateway'))
                    ->options($gatewayDetector->getGatewayOptions())
                    ->query(fn (Builder $query, array $data): Builder => $query),

                Tables\Filters\SelectFilter::make('status')
                    ->label(__('filament-cashier::subscriptions.filters.status'))
                    ->options(
                        collect(SubscriptionStatus::cases())
                            ->mapWithKeys(fn (SubscriptionStatus $status) => [$status->value => $status->label()])
                            ->toArray()
                    )
                    ->query(fn (Builder $query, array $data): Builder => $query),
            ])
            ->actions([
                ViewAction::make(),

                Action::make('cancel')
                    ->label(__('filament-cashier::subscriptions.actions.cancel'))
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->visible(fn (UnifiedSubscription $record): bool => $record->status->isCancelable())
                    ->requiresConfirmation()
                    ->modalHeading(fn (UnifiedSubscription $record): string => __('filament-cashier::subscriptions.actions.cancel_heading', [
                        'gateway' => $record->gatewayConfig()['label'],
                    ]))
                    ->modalDescription(__('filament-cashier::subscriptions.actions.cancel_description'))
                    ->action(function (UnifiedSubscription $record): void {
                        $user = auth()->user();

                        if (! $user instanceof Model) {
                            throw new AuthorizationException('Not authorized to cancel this subscription.');
                        }

                        $subscription = app(FindOwnerSubscription::class)->handle($record->gateway, $record->id);

                        if ($subscription === null || ! app(SubscriptionPolicy::class)->cancel($user, $subscription->original)) {
                            throw new AuthorizationException('Not authorized to cancel this subscription.');
                        }

                        app(ChangeCustomerSubscription::class)->cancelForOwner($user, $subscription->gateway, $subscription->id);
                    })
                    ->successNotificationTitle(__('filament-cashier::subscriptions.actions.cancel_success')),

                Action::make('resume')
                    ->label(__('filament-cashier::subscriptions.actions.resume'))
                    ->icon('heroicon-o-play')
                    ->color('success')
                    ->visible(fn (UnifiedSubscription $record): bool => $record->status->isResumable())
                    ->requiresConfirmation()
                    ->action(function (UnifiedSubscription $record): void {
                        $user = auth()->user();

                        if (! $user instanceof Model) {
                            throw new AuthorizationException('Not authorized to resume this subscription.');
                        }

                        $subscription = app(FindOwnerSubscription::class)->handle($record->gateway, $record->id);

                        if ($subscription === null || ! app(SubscriptionPolicy::class)->resume($user, $subscription->original)) {
                            throw new AuthorizationException('Not authorized to resume this subscription.');
                        }

                        app(ChangeCustomerSubscription::class)->resumeForOwner($user, $subscription->gateway, $subscription->id);
                    })
                    ->successNotificationTitle(__('filament-cashier::subscriptions.actions.resume_success')),

                Action::make('view_external')
                    ->label(fn (UnifiedSubscription $record): string => __('filament-cashier::subscriptions.actions.view_external', [
                        'gateway' => $record->gatewayConfig()['label'],
                    ]))
                    ->icon('heroicon-o-arrow-top-right-on-square')
                    ->url(fn (UnifiedSubscription $record): string => $record->externalDashboardUrl())
                    ->openUrlInNewTab(),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    BulkAction::make('cancel')
                        ->label(__('filament-cashier::subscriptions.bulk.cancel'))
                        ->icon('heroicon-o-x-circle')
                        ->color('danger')
                        ->requiresConfirmation()
                        ->action(function (Collection $records): void {
                            $user = auth()->user();

                            if (! $user instanceof Model) {
                                throw new AuthorizationException('Not authorized to cancel subscriptions.');
                            }

                            $references = $records
                                ->map(fn (UnifiedSubscription $record): array => [
                                    'gateway' => $record->gateway,
                                    'id' => $record->id,
                                ])
                                ->values()
                                ->all();

                            app(ChangeCustomerSubscription::class)->cancelManyForOwner($user, $references);
                        }),
                ]),
            ])
            ->defaultSort('createdAt', 'desc')
            ->poll(config('filament-cashier.tables.polling_interval', '45s'))
            ->emptyStateHeading(__('filament-cashier::subscriptions.empty.title'))
            ->emptyStateDescription(__('filament-cashier::subscriptions.empty.description'))
            ->emptyStateIcon('heroicon-o-credit-card');
    }
}
