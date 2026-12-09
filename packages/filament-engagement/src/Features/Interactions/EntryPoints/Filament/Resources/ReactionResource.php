<?php

declare(strict_types=1);

namespace AIArmada\FilamentEngagement\Features\Interactions\EntryPoints\Filament\Resources;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\FilamentPermission;
use AIArmada\CommerceSupport\Support\JsonDisplay;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\Engagement\Features\Interactions\Api\InteractionsApi;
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

final class ReactionResource extends Resource
{
    /**
     * @return class-string<Model>
     */
    public static function getModel(): string
    {
        return ModelClassGuard::assertModelClass(app(InteractionsApi::class)->reactionModelClass()());
    }

    public static function canViewAny(): bool
    {
        return FilamentPermission::hasAbility('reaction.viewAny') && OwnerUiScope::canCreate(static::getModel()) && parent::canViewAny();
    }

    public static function canView(Model $record): bool
    {
        $modelClass = static::getModel();

        return $record instanceof $modelClass && FilamentPermission::hasAbility('reaction.view') && OwnerUiScope::canAccessRecord($record, includeGlobal: false) && parent::canView($record);
    }

    public static function canEdit(Model $record): bool
    {
        $modelClass = static::getModel();

        return $record instanceof $modelClass && FilamentPermission::hasAbility('reaction.update') && OwnerUiScope::canMutateRecord($record) && parent::canEdit($record);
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
        return (int) config('filament-engagement.resources.navigation_sort.reaction');
    }

    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-star';

    public static function getEloquentQuery(): Builder
    {
        return OwnerUiScope::apply(parent::getEloquentQuery(), includeGlobal: false);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('reactor_type')->badge(),
                Tables\Columns\TextColumn::make('reactor_id'),
                Tables\Columns\TextColumn::make('reactable_type')->badge(),
                Tables\Columns\TextColumn::make('reactable_id'),
                Tables\Columns\TextColumn::make('reaction_type')->badge(),
                Tables\Columns\TextColumn::make('status')->badge(),
                Tables\Columns\TextColumn::make('reacted_at')->dateTime()->sortable(),
                Tables\Columns\TextColumn::make('removed_at')->dateTime(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('reaction_type')
                    ->options([
                        'like' => 'Like',
                        'love' => 'Love',
                        'useful' => 'Useful',
                        'support' => 'Support',
                        'amin' => 'Amin',
                        'insightful' => 'Insightful',
                        'funny' => 'Funny',
                    ]),
                Tables\Filters\SelectFilter::make('status')
                    ->options([
                        'active' => 'Active',
                        'removed' => 'Removed',
                    ]),
            ])
            ->actions([
                Action::make('remove')
                    ->authorize(fn (Model $record): bool => self::canEdit($record))
                    ->visible(fn (Model $record): bool => self::hasStatus($record, 'active'))
                    ->action(function (Model $record): void {
                        $record = ActionRecordResolver::resolve($record);
                        app(InteractionsApi::class)->removeReactionById((string) $record->getKey());
                    })
                    ->requiresConfirmation(),
                Action::make('restore')
                    ->authorize(fn (Model $record): bool => self::canEdit($record))
                    ->visible(fn (Model $record): bool => self::hasStatus($record, 'removed'))
                    ->action(function (Model $record): Model {
                        $record = ActionRecordResolver::resolve($record);
                        app(InteractionsApi::class)->restoreReactionById((string) $record->getKey());

                        return $record->refresh();
                    })
                    ->requiresConfirmation(),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->schema([
                Section::make()->schema([
                    Infolists\Components\TextEntry::make('reactor_type'),
                    Infolists\Components\TextEntry::make('reactor_id'),
                    Infolists\Components\TextEntry::make('reactable_type'),
                    Infolists\Components\TextEntry::make('reactable_id'),
                    Infolists\Components\TextEntry::make('reaction_type'),
                    Infolists\Components\TextEntry::make('status'),
                    Infolists\Components\TextEntry::make('reacted_at')->dateTime(),
                    Infolists\Components\TextEntry::make('removed_at')->dateTime(),
                    Infolists\Components\TextEntry::make('source'),
                    Infolists\Components\TextEntry::make('metadata')
                        ->formatStateUsing(fn (mixed $state): string => JsonDisplay::format($state))
                        ->html(),
                ]),
            ]);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->schema([
            Forms\Components\TextInput::make('reactor_type'),
            Forms\Components\TextInput::make('reactor_id'),
            Forms\Components\TextInput::make('reactable_type'),
            Forms\Components\TextInput::make('reactable_id'),
            Forms\Components\TextInput::make('reaction_type'),
            Forms\Components\TextInput::make('status'),
            Forms\Components\DateTimePicker::make('reacted_at'),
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
            'index' => ReactionResource\Pages\ListReactions::route('/'),
            'view' => ReactionResource\Pages\ViewReaction::route('/{record}'),
        ];
    }
}
