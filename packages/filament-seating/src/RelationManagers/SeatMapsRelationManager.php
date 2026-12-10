<?php

declare(strict_types=1);

namespace AIArmada\FilamentSeating\RelationManagers;

use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Filament\Concerns\VerifiesRelationManagerOwnerContext;
use AIArmada\FilamentSeating\Resources\SeatMapResource;
use AIArmada\FilamentSeating\Schemas\SeatMapFormSchema;
use AIArmada\FilamentSeating\Tables\SeatMapTable;
use AIArmada\Seating\Features\Maps\Api\MapsApi;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;

class SeatMapsRelationManager extends RelationManager
{
    use VerifiesRelationManagerOwnerContext;

    protected static string $relationship = 'seatMaps';

    protected static ?string $title = 'Seat Maps';

    public function getRelationship(): Relation | Builder
    {
        return parent::getRelationship()->withCount('sections');
    }

    public function form(Schema $schema): Schema
    {
        return $schema->schema(SeatMapFormSchema::make());
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('name')
            ->columns(SeatMapTable::columns())
            ->filters(SeatMapTable::filters())
            ->headerActions([
                CreateAction::make()
                    ->visible(fn (): bool => SeatMapResource::canCreate())
                    ->using(function (array $data): Model {
                        abort_unless(SeatMapResource::canCreate(), 403);

                        $seatMap = app(MapsApi::class)->createSeatMap($data, $this->hostReference());

                        return $this->relatedRecord($seatMap->id);
                    }),
            ])
            ->actions([
                EditAction::make()
                    ->visible(fn (Model $record): bool => SeatMapResource::canEdit($record))
                    ->using(function (Model $record, array $data): Model {
                        abort_unless(SeatMapResource::canEdit($record), 403);

                        app(MapsApi::class)->updateSeatMap((string) $record->getKey(), $data, $this->hostReference());

                        return $record->refresh();
                    }),
                DeleteAction::make()
                    ->visible(fn (Model $record): bool => SeatMapResource::canDelete($record))
                    ->using(function (Model $record): bool {
                        abort_unless(SeatMapResource::canDelete($record), 403);

                        return app(MapsApi::class)->deleteSeatMap((string) $record->getKey(), $this->hostReference());
                    }),
            ]);
    }

    private function hostReference(): RecordReference
    {
        $owner = $this->getOwnerRecord();

        return new RecordReference($owner->getMorphClass(), (string) $owner->getKey());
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
