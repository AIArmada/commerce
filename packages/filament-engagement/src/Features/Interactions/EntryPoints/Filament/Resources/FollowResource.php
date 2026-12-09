<?php

declare(strict_types=1);

namespace AIArmada\FilamentEngagement\Features\Interactions\EntryPoints\Filament\Resources;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\FilamentPermission;
use AIArmada\CommerceSupport\Support\JsonDisplay;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\Engagement\Features\Interactions\Api\InteractionsApi;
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
    /**
     * @return class-string<Model>
     */
    public static function getModel(): string
    {
        return ModelClassGuard::assertModelClass(app(InteractionsApi::class)->followModelClass()());
    }

    public static function canViewAny(): bool
    {
        return FilamentPermission::hasAbility('follow.viewAny') && OwnerUiScope::canCreate(static::getModel()) && parent::canViewAny();
    }

    public static function canView(Model $record): bool
    {
        $modelClass = static::getModel();

        return $record instanceof $modelClass && FilamentPermission::hasAbility('follow.view') && OwnerUiScope::canAccessRecord($record, includeGlobal: false) && parent::canView($record);
    }

    public static function canEdit(Model $record): bool
    {
        $modelClass = static::getModel();

        return $record instanceof $modelClass && FilamentPermission::hasAbility('follow.update') && OwnerUiScope::canMutateRecord($record) && parent::canEdit($record);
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
                    ->options(fn (): array => app(InteractionsApi::class)->followFollowerTypeOptions())
                    ->label('Follower Type'),
                Tables\Filters\SelectFilter::make('followable_type')
                    ->options(fn (): array => app(InteractionsApi::class)->followFollowableTypeOptions())
                    ->label('Followable Type'),
            ])
            ->actions([
                Action::make('mute')
                    ->authorize(fn (Model $record): bool => self::canEdit($record))
                    ->action(function (Model $record): Model {
                        $record = ActionRecordResolver::resolve($record);
                        app(InteractionsApi::class)->muteFollowById((string) $record->getKey());

                        return $record->refresh();
                    })
                    ->requiresConfirmation()
                    ->visible(fn (Model $record): bool => self::hasStatus($record, 'active')),
                Action::make('unmute')
                    ->authorize(fn (Model $record): bool => self::canEdit($record))
                    ->action(function (Model $record): Model {
                        $record = ActionRecordResolver::resolve($record);
                        app(InteractionsApi::class)->unmuteFollowById((string) $record->getKey());

                        return $record->refresh();
                    })
                    ->requiresConfirmation()
                    ->visible(fn (Model $record): bool => self::hasStatus($record, 'muted')),
                Action::make('unfollow')
                    ->authorize(fn (Model $record): bool => self::canEdit($record))
                    ->action(function (Model $record): void {
                        $record = ActionRecordResolver::resolve($record);
                        app(InteractionsApi::class)->unfollowById((string) $record->getKey());
                    })
                    ->requiresConfirmation()
                    ->visible(fn (Model $record): bool => self::hasStatus($record, 'active')),
            ])
            ->bulkActions([
                BulkAction::make('mute')
                    ->authorize(fn (): bool => FilamentPermission::hasAbility('follow.update') && OwnerUiScope::canCreate(static::getModel()))
                    ->action(function ($records): void {
                        BulkRecordProcessor::eachInChunks($records, static::getModel(), function (Model $record): void {
                            abort_unless(static::canEdit($record), 403);

                            if (! static::hasStatus($record, 'active')) {
                                return;
                            }

                            app(InteractionsApi::class)->muteFollowById((string) $record->getKey());
                        });
                    }),
                BulkAction::make('unfollow')
                    ->authorize(fn (): bool => FilamentPermission::hasAbility('follow.update') && OwnerUiScope::canCreate(static::getModel()))
                    ->action(function ($records): void {
                        BulkRecordProcessor::eachInChunks($records, static::getModel(), function (Model $record): void {
                            abort_unless(static::canEdit($record), 403);

                            if (! static::hasStatus($record, 'active')) {
                                return;
                            }

                            app(InteractionsApi::class)->unfollowById((string) $record->getKey());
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

    private static function hasStatus(Model $record, string $status): bool
    {
        $value = $record->getAttribute('status');

        return ($value instanceof BackedEnum ? $value->value : $value) === $status;
    }

    public static function getPages(): array
    {
        return [
            'index' => FollowResource\Pages\ListFollows::route('/'),
        ];
    }
}
