<?php

declare(strict_types=1);

namespace AIArmada\FilamentEngagement\Features\Interactions\EntryPoints\Filament\Resources;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\FilamentPermission;
use AIArmada\CommerceSupport\Support\JsonDisplay;
use AIArmada\Engagement\Contracts\CanInteract;
use AIArmada\Engagement\Contracts\Followable;
use AIArmada\Engagement\Features\Interactions\Actions\ManageInteractionsAction;
use AIArmada\Engagement\Features\Interactions\Models\Follow;
use AIArmada\FilamentEngagement\Support\ActionRecordResolver;
use AIArmada\FilamentEngagement\Support\BulkRecordProcessor;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Infolists;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

final class FollowResource extends Resource
{
    protected static ?string $model = Follow::class;

    public static function canViewAny(): bool
    {
        return FilamentPermission::hasAbility('follow.viewAny') && OwnerUiScope::canCreate(Follow::class) && parent::canViewAny();
    }

    public static function canView(Model $record): bool
    {
        return $record instanceof Follow && FilamentPermission::hasAbility('follow.view') && OwnerUiScope::canAccessRecord($record, includeGlobal: false) && parent::canView($record);
    }

    public static function canEdit(Model $record): bool
    {
        return $record instanceof Follow && FilamentPermission::hasAbility('follow.update') && OwnerUiScope::canMutateRecord($record) && parent::canEdit($record);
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

    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-heart';

    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-engagement.navigation.group');
    }

    public static function getNavigationSort(): int
    {
        return (int) config('filament-engagement.resources.navigation_sort.follow');
    }

    public static function getEloquentQuery(): Builder
    {
        return OwnerUiScope::apply(parent::getEloquentQuery(), includeGlobal: false)
            ->latest('followed_at');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('follower_type')->label('Follower Type')->badge(),
                Tables\Columns\TextColumn::make('follower_id')->label('Follower ID'),
                Tables\Columns\TextColumn::make('followable_type')->label('Followable Type')->badge(),
                Tables\Columns\TextColumn::make('followable_id')->label('Followable ID'),
                Tables\Columns\TextColumn::make('status')->badge()->colors([
                    'success' => 'active',
                    'warning' => 'muted',
                    'danger' => 'unfollowed',
                    'gray' => 'blocked',
                ]),
                Tables\Columns\TextColumn::make('notification_level')->badge(),
                Tables\Columns\TextColumn::make('followed_at')->dateTime()->sortable(),
                Tables\Columns\TextColumn::make('unfollowed_at')->dateTime()->placeholder('-'),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')->options([
                    'active' => 'Active',
                    'muted' => 'Muted',
                    'unfollowed' => 'Unfollowed',
                    'blocked' => 'Blocked',
                ]),
                Tables\Filters\SelectFilter::make('follower_type')
                    ->options(fn (): array => OwnerUiScope::apply(Follow::query(), includeGlobal: false)
                        ->select('follower_type')
                        ->distinct()
                        ->orderBy('follower_type')
                        ->pluck('follower_type', 'follower_type')
                        ->all())
                    ->label('Follower Type'),
                Tables\Filters\SelectFilter::make('followable_type')
                    ->options(fn (): array => OwnerUiScope::apply(Follow::query(), includeGlobal: false)
                        ->select('followable_type')
                        ->distinct()
                        ->orderBy('followable_type')
                        ->pluck('followable_type', 'followable_type')
                        ->all())
                    ->label('Followable Type'),
            ])
            ->actions([
                Action::make('mute')
                    ->authorize(fn (Follow $record): bool => static::canEdit($record))
                    ->action(function (Follow $record): Follow {
                        $record = ActionRecordResolver::resolve($record);

                        return app(ManageInteractionsAction::class)->muteFollow(ActionRecordResolver::requireCapability($record->follower, CanInteract::class), ActionRecordResolver::requireCapability($record->followable, Followable::class));
                    })
                    ->requiresConfirmation()
                    ->visible(fn (Follow $record) => $record->isActive()),
                Action::make('unmute')
                    ->authorize(fn (Follow $record): bool => static::canEdit($record))
                    ->action(function (Follow $record): Follow {
                        $record = ActionRecordResolver::resolve($record);

                        return app(ManageInteractionsAction::class)->unmuteFollow(ActionRecordResolver::requireCapability($record->follower, CanInteract::class), ActionRecordResolver::requireCapability($record->followable, Followable::class));
                    })
                    ->requiresConfirmation()
                    ->visible(fn (Follow $record) => $record->isMuted()),
                Action::make('unfollow')
                    ->authorize(fn (Follow $record): bool => static::canEdit($record))
                    ->action(function (Follow $record): void {
                        $record = ActionRecordResolver::resolve($record);
                        app(ManageInteractionsAction::class)->unfollow(ActionRecordResolver::requireCapability($record->follower, CanInteract::class), ActionRecordResolver::requireCapability($record->followable, Followable::class));
                    })
                    ->requiresConfirmation()
                    ->visible(fn (Follow $record) => $record->isActive()),
            ])
            ->bulkActions([
                BulkAction::make('mute')
                    ->authorize(fn (): bool => FilamentPermission::hasAbility('follow.update') && OwnerUiScope::canCreate(Follow::class))
                    ->action(function ($records): void {
                        BulkRecordProcessor::eachInChunks($records, Follow::class, function (Follow $record): void {
                            abort_unless(static::canEdit($record), 403);

                            if (! $record->isActive()) {
                                return;
                            }

                            app(ManageInteractionsAction::class)
                                ->muteFollow(ActionRecordResolver::requireCapability($record->follower, CanInteract::class), ActionRecordResolver::requireCapability($record->followable, Followable::class));
                        });
                    }),
                BulkAction::make('unfollow')
                    ->authorize(fn (): bool => FilamentPermission::hasAbility('follow.update') && OwnerUiScope::canCreate(Follow::class))
                    ->action(function ($records): void {
                        BulkRecordProcessor::eachInChunks($records, Follow::class, function (Follow $record): void {
                            abort_unless(static::canEdit($record), 403);

                            if (! $record->isActive()) {
                                return;
                            }

                            app(ManageInteractionsAction::class)
                                ->unfollow(ActionRecordResolver::requireCapability($record->follower, CanInteract::class), ActionRecordResolver::requireCapability($record->followable, Followable::class));
                        });
                    }),
            ])
            ->defaultSort('followed_at', 'desc');
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->schema([
            Section::make()->schema([
                Infolists\Components\TextEntry::make('follower_type'),
                Infolists\Components\TextEntry::make('follower_id'),
                Infolists\Components\TextEntry::make('followable_type'),
                Infolists\Components\TextEntry::make('followable_id'),
                Infolists\Components\TextEntry::make('status')->badge(),
                Infolists\Components\TextEntry::make('notification_level'),
                Infolists\Components\TextEntry::make('followed_at')->dateTime(),
                Infolists\Components\TextEntry::make('muted_at')->dateTime(),
                Infolists\Components\TextEntry::make('unfollowed_at')->dateTime(),
                Infolists\Components\TextEntry::make('metadata')
                    ->formatStateUsing(fn (mixed $state): string => JsonDisplay::format($state))
                    ->html()
                    ->visible(fn (?array $state): bool => ! empty($state)),
            ])->columns(2),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => FollowResource\Pages\ListFollows::route('/'),
        ];
    }
}
