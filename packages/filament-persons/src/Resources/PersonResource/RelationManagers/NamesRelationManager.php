<?php

declare(strict_types=1);

namespace AIArmada\FilamentPersons\Resources\PersonResource\RelationManagers;

use AIArmada\CommerceSupport\Filament\Concerns\VerifiesRelationManagerOwnerContext;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\FilamentPersons\Queries\LanguageOptions;
use AIArmada\FilamentPersons\Resources\PersonResource;
use AIArmada\Persons\Enums\PersonNameType;
use AIArmada\Persons\Features\Identity\Api\IdentityApi;
use AIArmada\Persons\Models\Person;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use InvalidArgumentException;

final class NamesRelationManager extends RelationManager
{
    use VerifiesRelationManagerOwnerContext;

    protected static string $relationship = 'names';

    protected static ?string $title = 'Names';

    protected static ?string $recordTitleAttribute = 'full_name';

    /**
     * @return array<string, string>
     */
    public static function getLanguageOptions(): array
    {
        return app(LanguageOptions::class)->get();
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->schema([
                Select::make('name_type')
                    ->options(PersonNameType::class)
                    ->required(),
                TextInput::make('full_name')
                    ->required()
                    ->maxLength(255),
                Select::make('language_code')
                    ->options(fn (): array => static::getLanguageOptions())
                    ->searchable()
                    ->preload()
                    ->required()
                    ->default('en'),
                Checkbox::make('is_primary'),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name_type')
                    ->badge()
                    ->sortable(),
                Tables\Columns\TextColumn::make('full_name')
                    ->searchable(),
                Tables\Columns\TextColumn::make('language_code')
                    ->badge(),
                Tables\Columns\IconColumn::make('is_primary')
                    ->boolean(),
            ])
            ->headerActions([
                CreateAction::make()
                    ->authorize(fn (): bool => PersonResource::canEdit($this->getOwnerRecord()) && OwnerUiScope::canMutateRecord($this->getOwnerRecord()))
                    ->using(function (array $data): Model {
                        $name = app(IdentityApi::class)->createPersonName((string) $this->person()->getKey(), $data);

                        return $this->relatedRecord($name->id);
                    }),
            ])
            ->actions([
                EditAction::make()
                    ->authorize(fn (): bool => PersonResource::canEdit($this->getOwnerRecord()) && OwnerUiScope::canMutateRecord($this->getOwnerRecord()))
                    ->using(function (Model $record, array $data): Model {
                        app(IdentityApi::class)->updatePersonName((string) $this->person()->getKey(), (string) $record->getKey(), $data);

                        return $record->refresh();
                    }),
                DeleteAction::make()
                    ->authorize(fn (): bool => PersonResource::canEdit($this->getOwnerRecord()) && OwnerUiScope::canMutateRecord($this->getOwnerRecord()))
                    ->using(fn (Model $record): bool => app(IdentityApi::class)->deletePersonName((string) $this->person()->getKey(), (string) $record->getKey())),
            ]);
    }

    private function relatedRecord(string $id): Model
    {
        $relationship = $this->getRelationship();

        if ($relationship instanceof Relation) {
            return $relationship->getQuery()->findOrFail($id);
        }

        return $relationship->findOrFail($id);
    }

    private function person(): Person
    {
        $record = $this->getOwnerRecord();

        if (! $record instanceof Person) {
            throw new InvalidArgumentException('Invalid person record.');
        }

        return $record;
    }
}
