<?php

declare(strict_types=1);

namespace AIArmada\FilamentPersons\Resources;

use AIArmada\CommerceSupport\Support\FilamentPermission;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\FilamentPersons\Resources\TitleResource\Pages\CreateTitle;
use AIArmada\FilamentPersons\Resources\TitleResource\Pages\EditTitle;
use AIArmada\FilamentPersons\Resources\TitleResource\Pages\ListTitles;
use AIArmada\FilamentPersons\Resources\TitleResource\Pages\ViewTitle;
use AIArmada\Persons\Features\Titles\Api\TitlesApi;
use AIArmada\Persons\Support\ModelResolver;
use BackedEnum;
use Filament\Actions;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;
use Throwable;
use UnitEnum;

class TitleResource extends Resource
{
    /**
     * @return class-string<Model>
     */
    public static function getModel(): string
    {
        return ModelClassGuard::assertModelClass(app(TitlesApi::class)->titleModelClass());
    }

    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-tag';

    protected static ?string $recordTitleAttribute = 'name';

    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-persons.navigation.group');
    }

    public static function getNavigationSort(): ?int
    {
        $sort = config('filament-persons.resources.navigation_sort.title');

        return is_numeric($sort) ? (int) $sort : null;
    }

    public static function canViewAny(): bool
    {
        return FilamentPermission::hasAbility('title.viewAny');
    }

    public static function canView(Model $record): bool
    {
        return FilamentPermission::hasAbility('title.view');
    }

    public static function canCreate(): bool
    {
        return FilamentPermission::hasAbility('title.create');
    }

    public static function canEdit(Model $record): bool
    {
        return FilamentPermission::hasAbility('title.update');
    }

    public static function canDelete(Model $record): bool
    {
        return FilamentPermission::hasAbility('title.delete');
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canViewAny();
    }

    public static function placementGuidance(?string $categoryId, ?string $usagePosition, int $position): string
    {
        if ($position < 1) {
            return __('Enter a position of 1 or higher.');
        }

        if ($categoryId === null || $categoryId === '' || $usagePosition === null || $usagePosition === '') {
            return __('Select a category and usage position to preview placement.');
        }

        $occupied = app(TitlesApi::class)->titlePositionOccupied($categoryId, $usagePosition, $position);

        return $occupied
            ? __('Position :position is already occupied; saving will consolidate the order and shift the other title.', ['position' => $position])
            : __('Saving will place this title at position :position and shift later titles in this category.', ['position' => $position]);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->columns(2)
                    ->components([
                        TextInput::make('name')
                            ->required()
                            ->maxLength(100),
                        TextInput::make('short_form')
                            ->maxLength(50),
                        Select::make('category_id')
                            ->relationship('category', 'name')
                            ->searchable()
                            ->preload()
                            ->live()
                            ->required(),
                        Select::make('usage_position')
                            ->options([
                                'before_name' => 'Before Name',
                                'after_name' => 'After Name',
                            ])
                            ->live()
                            ->required(),
                        TextInput::make('sort_order')
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->live(onBlur: true)
                            ->default(1)
                            ->helperText(function (Get $get): string {
                                $categoryId = $get('category_id');
                                $usagePosition = $get('usage_position');

                                return static::placementGuidance(
                                    is_scalar($categoryId) ? (string) $categoryId : null,
                                    is_scalar($usagePosition) ? (string) $usagePosition : null,
                                    (int) $get('sort_order'),
                                );
                            }),
                        TextInput::make('language_code')
                            ->maxLength(10),
                        Textarea::make('description'),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        $columns = [
            Tables\Columns\TextColumn::make('name')
                ->searchable()
                ->sortable(),
            Tables\Columns\TextColumn::make('short_form')
                ->badge(),
            Tables\Columns\TextColumn::make('category.name')
                ->sortable(),
        ];

        if (ModelResolver::countryClass() !== null) {
            $columns[] = Tables\Columns\TextColumn::make('country.name')
                ->label('Country')
                ->sortable();
        }

        return $table
            ->columns([
                ...$columns,
                Tables\Columns\TextColumn::make('usage_position')
                    ->badge(),
                Tables\Columns\TextColumn::make('sort_order')
                    ->numeric()
                    ->sortable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('category_id')
                    ->label('Category')
                    ->relationship('category', 'name')
                    ->searchable()
                    ->preload(),
                ...(
                    ModelResolver::countryClass() !== null
                    ? [Tables\Filters\SelectFilter::make('country_id')
                        ->label('Country')
                        ->relationship('country', 'name')
                        ->searchable()
                        ->preload()]
                    : []
                ),
                Tables\Filters\SelectFilter::make('usage_position')
                    ->options([
                        'before_name' => 'Before Name',
                        'after_name' => 'After Name',
                    ]),
            ])
            ->recordActions([
                Actions\ViewAction::make(),
                Actions\EditAction::make(),
            ])
            ->toolbarActions([
                Actions\BulkActionGroup::make([
                    Actions\DeleteBulkAction::make()->using(static function (Actions\DeleteBulkAction $action, Collection | LazyCollection $records): void {
                        foreach ($records as $record) {
                            try {
                                if (! $record instanceof Model || ! self::canDelete($record) || ! app(TitlesApi::class)->deleteTitle((string) $record->getKey())) {
                                    $action->reportBulkProcessingFailure();
                                }
                            } catch (Throwable $exception) {
                                $action->reportBulkProcessingFailure();
                                report($exception);
                            }
                        }
                    }),
                ]),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->columns(2)
                    ->components([
                        TextEntry::make('name'),
                        TextEntry::make('short_form'),
                        TextEntry::make('category.name'),
                        TextEntry::make('usage_position'),
                        TextEntry::make('sort_order'),
                        TextEntry::make('language_code'),
                        TextEntry::make('description'),
                    ]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTitles::route('/'),
            'create' => CreateTitle::route('/create'),
            'view' => ViewTitle::route('/{record}'),
            'edit' => EditTitle::route('/{record}/edit'),
        ];
    }
}
