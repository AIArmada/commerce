<?php

declare(strict_types=1);

namespace AIArmada\FilamentPersons\Resources;

use AIArmada\CommerceSupport\Support\FilamentPermission;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\FilamentPersons\Resources\TitleIssuerResource\Pages\CreateTitleIssuer;
use AIArmada\FilamentPersons\Resources\TitleIssuerResource\Pages\EditTitleIssuer;
use AIArmada\FilamentPersons\Resources\TitleIssuerResource\Pages\ListTitleIssuers;
use AIArmada\FilamentPersons\Resources\TitleIssuerResource\Pages\ViewTitleIssuer;
use AIArmada\Persons\Features\Titles\Api\TitlesApi;
use BackedEnum;
use Filament\Actions;
use Filament\Forms\Components\Select;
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

class TitleIssuerResource extends Resource
{
    /**
     * @return class-string<Model>
     */
    public static function getModel(): string
    {
        return ModelClassGuard::assertModelClass(app(TitlesApi::class)->titleIssuerModelClass());
    }

    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-building-library';

    protected static ?string $recordTitleAttribute = 'issuer_name';

    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-persons.navigation.group');
    }

    public static function getNavigationSort(): ?int
    {
        $sort = config('filament-persons.resources.navigation_sort.title_issuer');

        return is_numeric($sort) ? (int) $sort : null;
    }

    public static function canViewAny(): bool
    {
        return FilamentPermission::hasAbility('title-issuer.viewAny');
    }

    public static function canView(Model $record): bool
    {
        return FilamentPermission::hasAbility('title-issuer.view');
    }

    public static function canCreate(): bool
    {
        return FilamentPermission::hasAbility('title-issuer.create');
    }

    public static function canEdit(Model $record): bool
    {
        return FilamentPermission::hasAbility('title-issuer.update');
    }

    public static function canDelete(Model $record): bool
    {
        return FilamentPermission::hasAbility('title-issuer.delete');
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canViewAny();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->columns(2)
                    ->components([
                        TextInput::make('issuer_name')
                            ->required()
                            ->maxLength(255),
                        Select::make('issuer_type')
                            ->options([
                                'government' => 'Government',
                                'royal' => 'Royal',
                                'religious_body' => 'Religious Body',
                                'university' => 'University',
                                'professional_board' => 'Professional Board',
                                'organization' => 'Organization',
                            ])
                            ->required(),
                        TextInput::make('institution_id')
                            ->label('Institution ID')
                            ->visible(fn (Get $get): bool => in_array(
                                $get('issuer_type'),
                                ['government', 'university'],
                                true,
                            ))
                            ->required(fn (Get $get): bool => in_array(
                                $get('issuer_type'),
                                ['government', 'university'],
                                true,
                            )),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('issuer_name')
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('issuer_type')
                    ->badge()
                    ->sortable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('issuer_type')
                    ->options([
                        'government' => 'Government',
                        'royal' => 'Royal',
                        'religious_body' => 'Religious Body',
                        'university' => 'University',
                        'professional_board' => 'Professional Board',
                        'organization' => 'Organization',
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
                                if (! $record instanceof Model || ! self::canDelete($record) || ! app(TitlesApi::class)->deleteTitleIssuer((string) $record->getKey())) {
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
                        TextEntry::make('issuer_name'),
                        TextEntry::make('issuer_type'),
                    ]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTitleIssuers::route('/'),
            'create' => CreateTitleIssuer::route('/create'),
            'view' => ViewTitleIssuer::route('/{record}'),
            'edit' => EditTitleIssuer::route('/{record}/edit'),
        ];
    }
}
