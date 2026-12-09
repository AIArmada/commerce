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

final class BookmarkResource extends Resource
{
    /**
     * @return class-string<Model>
     */
    public static function getModel(): string
    {
        return ModelClassGuard::assertModelClass(app(InteractionsApi::class)->bookmarkModelClass()());
    }

    public static function canViewAny(): bool
    {
        return FilamentPermission::hasAbility('bookmark.viewAny') && OwnerUiScope::canCreate(static::getModel()) && parent::canViewAny();
    }

    public static function canView(Model $record): bool
    {
        $modelClass = static::getModel();

        return $record instanceof $modelClass && FilamentPermission::hasAbility('bookmark.view') && OwnerUiScope::canAccessRecord($record, includeGlobal: false) && parent::canView($record);
    }

    public static function canEdit(Model $record): bool
    {
        $modelClass = static::getModel();

        return $record instanceof $modelClass && FilamentPermission::hasAbility('bookmark.update') && OwnerUiScope::canMutateRecord($record) && parent::canEdit($record);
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

    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-bookmark';

    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-engagement.navigation.group');
    }

    public static function getNavigationSort(): int
    {
        return (int) config('filament-engagement.resources.navigation_sort.bookmark');
    }

    public static function getEloquentQuery(): Builder
    {
        return OwnerUiScope::apply(parent::getEloquentQuery(), includeGlobal: false)
            ->latest('bookmarked_at');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('bookmarker_type')->label('Bookmarker Type')->badge(),
                Tables\Columns\TextColumn::make('bookmarker_id')->label('Bookmarker ID'),
                Tables\Columns\TextColumn::make('bookmarkable_type')->label('Bookmarkable Type')->badge(),
                Tables\Columns\TextColumn::make('bookmarkable_id')->label('Bookmarkable ID'),
                Tables\Columns\TextColumn::make('status')->badge()->colors([
                    'success' => 'active',
                    'danger' => 'removed',
                    'warning' => 'archived',
                ]),
                Tables\Columns\TextColumn::make('notes')->limit(50),
                Tables\Columns\TextColumn::make('bookmarked_at')->dateTime()->sortable(),
                Tables\Columns\TextColumn::make('removed_at')->dateTime()->placeholder('-'),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')->options([
                    'active' => 'Active',
                    'removed' => 'Removed',
                    'archived' => 'Archived',
                ]),
                Tables\Filters\SelectFilter::make('bookmarker_type')
                    ->options(fn (): array => app(InteractionsApi::class)->bookmarkBookmarkerTypeOptions())
                    ->label('Bookmarker Type'),
                Tables\Filters\SelectFilter::make('bookmarkable_type')
                    ->options(fn (): array => app(InteractionsApi::class)->bookmarkBookmarkableTypeOptions())
                    ->label('Bookmarkable Type'),
            ])
            ->actions([
                Action::make('remove')
                    ->authorize(fn (Model $record): bool => self::canEdit($record))
                    ->action(function (Model $record): void {
                        $record = ActionRecordResolver::resolve($record);
                        app(InteractionsApi::class)->removeBookmarkById((string) $record->getKey());
                    })
                    ->requiresConfirmation()
                    ->visible(fn (Model $record): bool => self::hasStatus($record, 'active')),
                Action::make('restore')
                    ->authorize(fn (Model $record): bool => self::canEdit($record))
                    ->action(function (Model $record): Model {
                        $record = ActionRecordResolver::resolve($record);
                        app(InteractionsApi::class)->restoreBookmarkById((string) $record->getKey());

                        return $record->refresh();
                    })
                    ->requiresConfirmation()
                    ->visible(fn (Model $record): bool => self::hasStatus($record, 'removed')),
            ])
            ->bulkActions([
                BulkAction::make('remove')
                    ->authorize(fn (): bool => FilamentPermission::hasAbility('bookmark.update') && OwnerUiScope::canCreate(static::getModel()))
                    ->action(function ($records): void {
                        BulkRecordProcessor::eachInChunks($records, static::getModel(), function (Model $record): void {
                            abort_unless(static::canEdit($record), 403);

                            if (! static::hasStatus($record, 'active')) {
                                return;
                            }

                            app(InteractionsApi::class)->removeBookmarkById((string) $record->getKey());
                        });
                    }),
            ])
            ->defaultSort('bookmarked_at', 'desc');
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->schema([
            Section::make()->schema([
                Infolists\Components\TextEntry::make('bookmarker_type'),
                Infolists\Components\TextEntry::make('bookmarker_id'),
                Infolists\Components\TextEntry::make('bookmarkable_type'),
                Infolists\Components\TextEntry::make('bookmarkable_id'),
                Infolists\Components\TextEntry::make('status')->badge(),
                Infolists\Components\TextEntry::make('notes'),
                Infolists\Components\TextEntry::make('bookmarked_at')->dateTime(),
                Infolists\Components\TextEntry::make('removed_at')->dateTime(),
                Infolists\Components\TextEntry::make('archived_at')->dateTime(),
                Infolists\Components\TextEntry::make('source'),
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
            'index' => BookmarkResource\Pages\ListBookmarks::route('/'),
            'view' => BookmarkResource\Pages\ViewBookmark::route('/{record}'),
        ];
    }
}
