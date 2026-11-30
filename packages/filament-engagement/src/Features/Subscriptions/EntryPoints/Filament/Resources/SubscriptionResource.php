<?php

declare(strict_types=1);

namespace AIArmada\FilamentEngagement\Features\Subscriptions\EntryPoints\Filament\Resources;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\FilamentPermission;
use AIArmada\CommerceSupport\Support\JsonDisplay;
use AIArmada\Engagement\Contracts\CanInteract;
use AIArmada\Engagement\Contracts\Subscribable;
use AIArmada\Engagement\Features\Subscriptions\Actions\ManageSubscriptionsAction;
use AIArmada\Engagement\Features\Subscriptions\Models\Subscription;
use AIArmada\FilamentEngagement\Support\ActionRecordResolver;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Infolists;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

final class SubscriptionResource extends Resource
{
    protected static ?string $model = Subscription::class;

    public static function canViewAny(): bool
    {
        return FilamentPermission::hasAbility('subscription.viewAny') && OwnerUiScope::canCreate(Subscription::class) && parent::canViewAny();
    }

    public static function canView(Model $record): bool
    {
        return $record instanceof Subscription && FilamentPermission::hasAbility('subscription.view') && OwnerUiScope::canAccessRecord($record, includeGlobal: false) && parent::canView($record);
    }

    public static function canEdit(Model $record): bool
    {
        return $record instanceof Subscription && FilamentPermission::hasAbility('subscription.update') && OwnerUiScope::canMutateRecord($record) && parent::canEdit($record);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-engagement.navigation.group');
    }

    public static function getNavigationSort(): int
    {
        return (int) config('filament-engagement.resources.navigation_sort.subscription');
    }

    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-bell';

    public static function getEloquentQuery(): Builder
    {
        return OwnerUiScope::apply(parent::getEloquentQuery(), includeGlobal: false);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('subscriber_type')->badge(),
                Tables\Columns\TextColumn::make('subscriber_id'),
                Tables\Columns\TextColumn::make('subscribable_type')->badge()->placeholder('-'),
                Tables\Columns\TextColumn::make('subscribable_id'),
                Tables\Columns\TextColumn::make('subscription_type')->badge(),
                Tables\Columns\TextColumn::make('status')->badge(),
                Tables\Columns\TextColumn::make('notification_level')->badge(),
                Tables\Columns\TextColumn::make('subscribed_at')->dateTime()->sortable(),
                Tables\Columns\TextColumn::make('expires_at')->dateTime(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('subscription_type')
                    ->options([
                        'updates' => 'Updates',
                    ]),
                Tables\Filters\SelectFilter::make('status')
                    ->options([
                        'active' => 'Active',
                        'muted' => 'Muted',
                        'unsubscribed' => 'Unsubscribed',
                        'expired' => 'Expired',
                    ]),
                Tables\Filters\SelectFilter::make('notification_level')
                    ->options([
                        'all' => 'All',
                        'none' => 'None',
                        'digest' => 'Digest',
                    ]),
            ])
            ->actions([
                Action::make('mute')
                    ->authorize(fn (Subscription $record): bool => static::canEdit($record))
                    ->action(function (Subscription $record): Subscription {
                        $record = ActionRecordResolver::resolve($record);

                        return app(ManageSubscriptionsAction::class)->muteSubscription($record);
                    })
                    ->requiresConfirmation(),
                Action::make('unmute')
                    ->authorize(fn (Subscription $record): bool => static::canEdit($record))
                    ->action(function (Subscription $record): Subscription {
                        $record = ActionRecordResolver::resolve($record);

                        return app(ManageSubscriptionsAction::class)->unmuteSubscription($record);
                    })
                    ->requiresConfirmation(),
                Action::make('unsubscribe')
                    ->authorize(fn (Subscription $record): bool => static::canEdit($record))
                    ->action(function (Subscription $record): void {
                        $record = ActionRecordResolver::resolve($record);
                        app(ManageSubscriptionsAction::class)->unsubscribe(
                            ActionRecordResolver::requireCapability($record->subscriber, CanInteract::class),
                            $record->subscribable === null ? null : ActionRecordResolver::requireCapability($record->subscribable, Subscribable::class),
                            $record->subscription_type,
                            $record->criteria ?? [],
                        );
                    })
                    ->requiresConfirmation(),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->schema([
                Section::make('Subscriber Information')->columns(2)->schema([
                    Infolists\Components\TextEntry::make('subscriber_type'),
                    Infolists\Components\TextEntry::make('subscriber_id'),
                ]),
                Section::make('Subscription Details')->columns(2)->schema([
                    Infolists\Components\TextEntry::make('subscribable_type'),
                    Infolists\Components\TextEntry::make('subscribable_id'),
                    Infolists\Components\TextEntry::make('subscription_type'),
                    Infolists\Components\TextEntry::make('status'),
                    Infolists\Components\TextEntry::make('subscribed_at')->dateTime(),
                    Infolists\Components\TextEntry::make('expires_at')->dateTime(),
                    Infolists\Components\TextEntry::make('muted_at')->dateTime(),
                    Infolists\Components\TextEntry::make('unsubscribed_at')->dateTime(),
                ]),
                Section::make('Criteria')
                    ->visible(fn (Subscription $record): bool => ! empty($record->criteria))
                    ->schema([
                        Infolists\Components\TextEntry::make('criteria')
                            ->formatStateUsing(fn (mixed $state): string => JsonDisplay::format($state))
                            ->html(),
                    ]),
                Section::make('Notification Preferences')->columns(2)->schema([
                    Infolists\Components\TextEntry::make('notification_level'),
                    Infolists\Components\TextEntry::make('notification_preferences')
                        ->formatStateUsing(fn (mixed $state): string => JsonDisplay::format($state))
                        ->html(),
                ]),
            ]);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->schema([
                Forms\Components\TextInput::make('subscriber_type'),
                Forms\Components\TextInput::make('subscriber_id'),
                Forms\Components\TextInput::make('subscribable_type'),
                Forms\Components\TextInput::make('subscribable_id'),
                Forms\Components\TextInput::make('subscription_type'),
                Forms\Components\TextInput::make('status'),
                Forms\Components\TextInput::make('notification_level'),
                Forms\Components\DateTimePicker::make('subscribed_at'),
                Forms\Components\DateTimePicker::make('expires_at'),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => SubscriptionResource\Pages\ListSubscriptions::route('/'),
            'view' => SubscriptionResource\Pages\ViewSubscription::route('/{record}'),
        ];
    }
}
