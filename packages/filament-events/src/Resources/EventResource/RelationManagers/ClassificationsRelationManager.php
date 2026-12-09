<?php

declare(strict_types=1);

namespace AIArmada\FilamentEvents\Resources\EventResource\RelationManagers;

use AIArmada\CommerceSupport\Filament\Concerns\VerifiesRelationManagerOwnerContext;
use AIArmada\Events\Features\Taxonomy\Api\TaxonomyApi;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Gate;

final class ClassificationsRelationManager extends RelationManager
{
    use VerifiesRelationManagerOwnerContext;

    protected static string $relationship = 'classifications';

    protected static ?string $title = 'Classifications';

    protected static ?string $recordTitleAttribute = 'taxonomy_code';

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(static fn (Builder $query): Builder => $query->with(['taxonomy', 'term']))
            ->columns([
                Tables\Columns\TextColumn::make('taxonomy.name')
                    ->label('Taxonomy')
                    ->badge()
                    ->color('info'),
                Tables\Columns\TextColumn::make('term.name')
                    ->label('Term')
                    ->weight('semibold'),
                Tables\Columns\IconColumn::make('is_primary')
                    ->boolean(),
                Tables\Columns\TextColumn::make('sort_order')
                    ->numeric()
                    ->alignCenter(),
            ])
            ->defaultSort('sort_order')
            ->filters([])
            ->headerActions([
                CreateAction::make()
                    ->authorize(fn (): bool => Gate::forUser(Filament::auth()->user())->allows('update', $this->getOwnerRecord()))
                    ->using(function (array $data): Model {
                        $classificationId = app(TaxonomyApi::class)->saveEventClassification((string) $this->getOwnerRecord()->getKey(), null, $data, Filament::auth()->user());

                        return $this->relatedRecord($classificationId);
                    })
                    ->form([
                        Select::make('event_taxonomy_id')
                            ->label('Taxonomy')
                            ->relationship('taxonomy', 'name')
                            ->required()
                            ->searchable()
                            ->preload()
                            ->live(),
                        Select::make('event_term_id')
                            ->label('Term')
                            ->required()
                            ->searchable()
                            ->preload()
                            ->relationship(
                                'term',
                                'name',
                                fn ($query, $get) => $query->where('event_taxonomy_id', $get('event_taxonomy_id'))
                            )
                            ->visible(fn ($get): bool => (bool) $get('event_taxonomy_id')),
                        Toggle::make('is_primary')
                            ->label('Primary'),
                        TextInput::make('sort_order')
                            ->numeric()
                            ->default(0)
                            ->integer(),
                    ]),
            ])
            ->actions([
                EditAction::make()
                    ->authorize(fn (): bool => Gate::forUser(Filament::auth()->user())->allows('update', $this->getOwnerRecord()))
                    ->using(function (Model $record, array $data): Model {
                        app(TaxonomyApi::class)->saveEventClassification((string) $this->getOwnerRecord()->getKey(), (string) $record->getKey(), $data, Filament::auth()->user());

                        return $record->refresh();
                    })
                    ->form([
                        Select::make('event_taxonomy_id')
                            ->label('Taxonomy')
                            ->relationship('taxonomy', 'name')
                            ->required()
                            ->searchable()
                            ->preload()
                            ->disabled(),
                        Select::make('event_term_id')
                            ->label('Term')
                            ->required()
                            ->searchable()
                            ->preload()
                            ->relationship('term', 'name', fn ($query, $get) => $query->where('event_taxonomy_id', $get('event_taxonomy_id'))),
                        Toggle::make('is_primary')
                            ->label('Primary'),
                        TextInput::make('sort_order')
                            ->numeric()
                            ->default(0)
                            ->integer(),
                    ]),
                DeleteAction::make()
                    ->authorize(fn (): bool => Gate::forUser(Filament::auth()->user())->allows('update', $this->getOwnerRecord()))
                    ->using(fn (Model $record): bool => app(TaxonomyApi::class)->deleteEventClassification((string) $this->getOwnerRecord()->getKey(), (string) $record->getKey(), Filament::auth()->user())),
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
}
