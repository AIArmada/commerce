<?php

declare(strict_types=1);

namespace AIArmada\FilamentShipping\Resources\ReturnAuthorizationResource\RelationManagers;

use AIArmada\CommerceSupport\Filament\Concerns\VerifiesRelationManagerOwnerContext;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\FilamentShipping\Support\StatusValue;
use AIArmada\Shipping\Features\Returns\Api\ManageReturnAuthorization;
use AIArmada\Shipping\Features\Returns\Api\ReturnsApi;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use LogicException;

class ItemsRelationManager extends RelationManager
{
    use VerifiesRelationManagerOwnerContext;

    protected static string $relationship = 'items';

    protected static ?string $recordTitleAttribute = 'name';

    public function form(Schema $schema): Schema
    {
        return $schema
            ->schema([
                Forms\Components\TextInput::make('name')
                    ->required()
                    ->maxLength(255),

                Forms\Components\TextInput::make('sku')
                    ->label('SKU')
                    ->maxLength(100),

                Forms\Components\TextInput::make('quantity_requested')
                    ->numeric()
                    ->required()
                    ->default(1)
                    ->minValue(1),
            ]);
    }

    public function table(Table $table): Table
    {
        $canUpdateReturn = function (): bool {
            $user = auth()->user();

            if ($user === null) {
                return false;
            }

            $owner = $this->getOwnerRecord();

            $authorizationClass = ModelClassGuard::assertModelClass(app(ReturnsApi::class)->returnAuthorizationModelClass());

            return $owner instanceof $authorizationClass
                && ! app(ReturnsApi::class)->isPackageReturn($owner->getAttributes())
                && (app(ReturnsApi::class)->isPendingStatus(StatusValue::fromRecord($owner)) || app(ReturnsApi::class)->isDraftStatus(StatusValue::fromRecord($owner)))
                && $user->can('update', $owner);
        };

        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->searchable()
                    ->sortable(),

                Tables\Columns\TextColumn::make('sku')
                    ->label('SKU')
                    ->searchable()
                    ->placeholder('-'),

                Tables\Columns\TextColumn::make('quantity_requested')
                    ->numeric()
                    ->sortable(),

                Tables\Columns\TextColumn::make('quantity_received')
                    ->numeric()
                    ->sortable(),

                Tables\Columns\TextColumn::make('condition')
                    ->badge()
                    ->color(fn (?string $state) => match ($state) {
                        'unopened' => 'success',
                        'opened' => 'info',
                        'damaged' => 'danger',
                        'defective' => 'warning',
                        default => 'gray',
                    }),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('condition')
                    ->options([
                        'unopened' => 'Unopened',
                        'opened' => 'Opened/Used',
                        'damaged' => 'Damaged',
                        'defective' => 'Defective',
                    ]),
            ])
            ->headerActions([
                CreateAction::make()
                    ->authorize($canUpdateReturn)
                    ->using(function (array $data): Model {
                        $owner = $this->getOwnerRecord();

                        $authorizationClass = ModelClassGuard::assertModelClass(app(ReturnsApi::class)->returnAuthorizationModelClass());

                        if (! $owner instanceof $authorizationClass) {
                            throw new LogicException('Return authorization is required.');
                        }

                        $id = app(ManageReturnAuthorization::class)->createItem((string) $owner->getKey(), $data);

                        return $this->relatedRecord($id);
                    }),
            ])
            ->actions([
                EditAction::make()
                    ->authorize($canUpdateReturn)
                    ->using(function (Model $record, array $data): Model {
                        app(ManageReturnAuthorization::class)->updateItem((string) $this->getOwnerRecord()->getKey(), (string) $record->getKey(), $data);

                        return $record->refresh();
                    }),
                DeleteAction::make()
                    ->authorize($canUpdateReturn)
                    ->using(fn (Model $record): bool => app(ManageReturnAuthorization::class)->deleteItem((string) $this->getOwnerRecord()->getKey(), (string) $record->getKey())),
            ])
            ->bulkActions([]);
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
