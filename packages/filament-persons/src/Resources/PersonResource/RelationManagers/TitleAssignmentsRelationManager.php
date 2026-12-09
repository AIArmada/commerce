<?php

declare(strict_types=1);

namespace AIArmada\FilamentPersons\Resources\PersonResource\RelationManagers;

use AIArmada\CommerceSupport\Filament\Concerns\VerifiesRelationManagerOwnerContext;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\FilamentPersons\Resources\PersonResource;
use AIArmada\Persons\Enums\AssignmentStatus;
use AIArmada\Persons\Features\Titles\Api\TitlesApi;
use AIArmada\Persons\Models\Person;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class TitleAssignmentsRelationManager extends RelationManager
{
    use VerifiesRelationManagerOwnerContext;

    protected static string $relationship = 'titleAssignments';

    protected static ?string $title = 'Titles';

    protected static ?string $recordTitleAttribute = 'title_id';

    public function form(Schema $schema): Schema
    {
        return $schema
            ->schema([
                Select::make('title_id')
                    ->label('Title')
                    ->relationship('title', 'name')
                    ->searchable()
                    ->preload()
                    ->required(),
                DatePicker::make('date_awarded'),
                DatePicker::make('date_expired'),
                Select::make('status')
                    ->options([
                        'active' => 'Active',
                        'revoked' => 'Revoked',
                        'expired' => 'Expired',
                    ])
                    ->default('active')
                    ->required(),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('title.name')
                    ->label('Title')
                    ->searchable(),
                Tables\Columns\TextColumn::make('title.sort_order')
                    ->label('Order')
                    ->numeric()
                    ->sortable(),
                Tables\Columns\TextColumn::make('title.usage_position')
                    ->badge(),
                Tables\Columns\TextColumn::make('status')
                    ->badge()
                    ->color(fn (AssignmentStatus $state): string => match ($state) {
                        AssignmentStatus::Active => 'success',
                        AssignmentStatus::Revoked => 'danger',
                        AssignmentStatus::Expired => 'warning',
                    }),
                Tables\Columns\TextColumn::make('date_awarded')
                    ->date()
                    ->placeholder('-'),
                Tables\Columns\TextColumn::make('date_expired')
                    ->date()
                    ->placeholder('-'),
            ])
            ->headerActions([
                CreateAction::make()
                    ->authorize(fn (): bool => PersonResource::canEdit($this->getOwnerRecord()) && OwnerUiScope::canMutateRecord($this->getOwnerRecord()))
                    ->using(function (array $data): Model {
                        $id = (string) $data['title_id'];
                        unset($data['title_id']);

                        $assignment = app(TitlesApi::class)->assignTitle((string) $this->person()->getKey(), $id, $data);

                        return $this->relatedRecord($assignment->id);
                    })
                    ->mutateFormDataUsing(function (array $data): array {
                        app(TitlesApi::class)->assertTitleExists((string) $data['title_id']);

                        $this->assertAssignmentData($data);

                        return $data;
                    }),
            ])
            ->actions([
                EditAction::make()
                    ->authorize(fn (): bool => PersonResource::canEdit($this->getOwnerRecord()) && OwnerUiScope::canMutateRecord($this->getOwnerRecord()))
                    ->using(function (Model $record, array $data): Model {
                        app(TitlesApi::class)->updateTitleAssignment((string) $this->person()->getKey(), (string) $record->getKey(), $data);

                        return $record->refresh();
                    })
                    ->mutateFormDataUsing(function (array $data, ?Model $record): array {
                        if (isset($data['title_id'])) {
                            app(TitlesApi::class)->assertTitleExists((string) $data['title_id']);
                        }

                        $this->assertAssignmentData($data, $record instanceof Model ? $record->getKey() : null);

                        return $data;
                    }),
                DeleteAction::make()
                    ->authorize(fn (): bool => PersonResource::canEdit($this->getOwnerRecord()) && OwnerUiScope::canMutateRecord($this->getOwnerRecord()))
                    ->using(fn (Model $record): bool => app(TitlesApi::class)->deleteTitleAssignment((string) $this->person()->getKey(), (string) $record->getKey())),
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

    /**
     * @param  array<string, mixed>  $data
     */
    private function assertAssignmentData(array $data, mixed $excludeId = null): void
    {
        $awarded = $data['date_awarded'] ?? null;
        $expired = $data['date_expired'] ?? null;

        if ($awarded !== null && $awarded !== '' && $expired !== null && $expired !== '' && (string) $expired < (string) $awarded) {
            throw ValidationException::withMessages([
                'date_expired' => ['The expiry date must be on or after the awarded date.'],
            ]);
        }

        if (! isset($data['title_id']) || ! is_scalar($data['title_id'])) {
            return;
        }

        $owner = $this->getOwnerRecord();

        $exists = app(TitlesApi::class)->personHasTitleAssignment(
            (string) $owner->getKey(),
            (string) $data['title_id'],
            $excludeId !== null && is_scalar($excludeId) ? (string) $excludeId : null,
        );

        if ($exists) {
            throw ValidationException::withMessages([
                'title_id' => ['This title is already assigned to the person.'],
            ]);
        }
    }
}
