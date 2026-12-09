<?php

declare(strict_types=1);

namespace AIArmada\FilamentPersons\Resources;

use AIArmada\CommerceSupport\Support\FilamentPermission;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\FilamentPersons\Resources\CredentialDefinitionResource\Pages\CreateCredentialDefinition;
use AIArmada\FilamentPersons\Resources\CredentialDefinitionResource\Pages\EditCredentialDefinition;
use AIArmada\FilamentPersons\Resources\CredentialDefinitionResource\Pages\ListCredentialDefinitions;
use AIArmada\FilamentPersons\Resources\CredentialDefinitionResource\Pages\ViewCredentialDefinition;
use AIArmada\Persons\Features\Credentials\Api\CredentialsApi;
use BackedEnum;
use Filament\Actions;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;
use Throwable;
use UnitEnum;

class CredentialDefinitionResource extends Resource
{
    /**
     * @return class-string<Model>
     */
    public static function getModel(): string
    {
        return ModelClassGuard::assertModelClass(app(CredentialsApi::class)->credentialDefinitionModelClass());
    }

    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-academic-cap';

    protected static ?string $recordTitleAttribute = 'name';

    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-persons.navigation.group');
    }

    public static function getNavigationSort(): ?int
    {
        $sort = config('filament-persons.resources.navigation_sort.credential_definition');

        return is_numeric($sort) ? (int) $sort : null;
    }

    public static function canViewAny(): bool
    {
        return FilamentPermission::hasAbility('credential-definition.viewAny');
    }

    public static function canView(Model $record): bool
    {
        return FilamentPermission::hasAbility('credential-definition.view');
    }

    public static function canCreate(): bool
    {
        return FilamentPermission::hasAbility('credential-definition.create');
    }

    public static function canEdit(Model $record): bool
    {
        return FilamentPermission::hasAbility('credential-definition.update');
    }

    public static function canDelete(Model $record): bool
    {
        return FilamentPermission::hasAbility('credential-definition.delete');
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
                        TextInput::make('name')
                            ->required()
                            ->maxLength(200),
                        TextInput::make('short_form')
                            ->maxLength(50),
                        TextInput::make('field')
                            ->maxLength(100),
                        Select::make('credential_type')
                            ->options([
                                'academic_degree' => 'Academic Degree',
                                'professional_license' => 'Professional License',
                                'certification' => 'Certification',
                            ])
                            ->required(),
                        TextInput::make('language_code')
                            ->maxLength(10),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('short_form')
                    ->badge(),
                Tables\Columns\TextColumn::make('credential_type')
                    ->badge()
                    ->sortable(),
                Tables\Columns\TextColumn::make('field')
                    ->placeholder('-'),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('credential_type')
                    ->options([
                        'academic_degree' => 'Academic Degree',
                        'professional_license' => 'Professional License',
                        'certification' => 'Certification',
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
                                if (! $record instanceof Model || ! self::canDelete($record) || ! app(CredentialsApi::class)->deleteCredentialDefinition((string) $record->getKey())) {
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
                        TextEntry::make('credential_type'),
                        TextEntry::make('field'),
                        TextEntry::make('language_code'),
                    ]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCredentialDefinitions::route('/'),
            'create' => CreateCredentialDefinition::route('/create'),
            'view' => ViewCredentialDefinition::route('/{record}'),
            'edit' => EditCredentialDefinition::route('/{record}/edit'),
        ];
    }
}
