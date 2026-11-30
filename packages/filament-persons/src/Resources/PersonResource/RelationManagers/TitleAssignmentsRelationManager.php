<?php

declare(strict_types=1);

namespace AIArmada\FilamentPersons\Resources\PersonResource\RelationManagers;

use AIArmada\CommerceSupport\Filament\Concerns\VerifiesRelationManagerOwnerContext;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\FilamentPersons\Resources\PersonResource;
use AIArmada\Persons\Enums\AssignmentStatus;
use AIArmada\Persons\Features\Titles\Actions\AssignTitleAction;
use AIArmada\Persons\Features\Titles\Models\Title;
use AIArmada\Persons\Features\Titles\Models\TitleAssignment;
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
                    ->using(function (array $data): TitleAssignment {
                        $id = (string) $data['title_id'];
                        unset($data['title_id']);

                        return app(AssignTitleAction::class)->execute($this->person(), $id, $data);
                    })
                    ->mutateFormDataUsing(function (array $data): array {
                        Title::query()->findOrFail($data['title_id']);

                        $this->assertAssignmentData($data);

                        return $data;
                    }),
            ])
            ->actions([
                EditAction::make()
                    ->authorize(fn (): bool => PersonResource::canEdit($this->getOwnerRecord()) && OwnerUiScope::canMutateRecord($this->getOwnerRecord()))
                    ->using(fn (TitleAssignment $record, array $data): TitleAssignment => app(AssignTitleAction::class)->update($this->person(), $record, $data))
                    ->mutateFormDataUsing(function (array $data, ?Model $record): array {
                        if (isset($data['title_id'])) {
                            Title::query()->findOrFail($data['title_id']);
                        }

                        $this->assertAssignmentData($data, $record instanceof TitleAssignment ? $record->getKey() : null);

                        return $data;
                    }),
                DeleteAction::make()
                    ->authorize(fn (): bool => PersonResource::canEdit($this->getOwnerRecord()) && OwnerUiScope::canMutateRecord($this->getOwnerRecord()))
                    ->using(fn (TitleAssignment $record): bool => app(AssignTitleAction::class)->delete($this->person(), $record)),
            ]);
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

        $exists = TitleAssignment::query()
            ->where('titleable_type', $owner->getMorphClass())
            ->where('titleable_id', $owner->getKey())
            ->where('title_id', (string) $data['title_id'])
            ->when($excludeId !== null, static fn ($query) => $query->whereKeyNot($excludeId))
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages([
                'title_id' => ['This title is already assigned to the person.'],
            ]);
        }
    }
}
