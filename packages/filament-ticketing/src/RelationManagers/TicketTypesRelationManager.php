<?php

declare(strict_types=1);

namespace AIArmada\FilamentTicketing\RelationManagers;

use AIArmada\CommerceSupport\Filament\Concerns\VerifiesRelationManagerOwnerContext;
use AIArmada\FilamentTicketing\Resources\TicketTypeResource;
use AIArmada\FilamentTicketing\Schemas\TicketTypeFormSchema;
use AIArmada\FilamentTicketing\Tables\TicketTypeTable;
use AIArmada\Ticketing\Features\TicketTypes\Api\TicketTypeApi;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;

class TicketTypesRelationManager extends RelationManager
{
    use VerifiesRelationManagerOwnerContext;

    protected static string $relationship = 'ticketTypes';

    protected static ?string $title = 'Ticket Types';

    public function form(Schema $schema): Schema
    {
        return $schema->schema(TicketTypeFormSchema::make($this->getOwnerRecord()));
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('name')
            ->columns(TicketTypeTable::columns())
            ->filters(TicketTypeTable::filters())
            ->headerActions([
                CreateAction::make()
                    ->visible(fn (): bool => TicketTypeResource::canCreate())
                    ->using(function (array $data): Model {
                        abort_unless(TicketTypeResource::canCreate(), 403);

                        $owner = $this->getOwnerRecord();

                        $ticketType = app(TicketTypeApi::class)->createTicketType(
                            $owner->getMorphClass(),
                            (string) $owner->getKey(),
                            $data,
                        );

                        return $this->relatedRecord((string) $ticketType->id);
                    }),
            ])
            ->actions([
                EditAction::make()
                    ->visible(fn (Model $record): bool => TicketTypeResource::canEdit($record))
                    ->using(function (Model $record, array $data): Model {
                        abort_unless(TicketTypeResource::canEdit($record), 403);

                        $owner = $this->getOwnerRecord();

                        app(TicketTypeApi::class)->updateTicketType(
                            (string) $record->getKey(),
                            $owner->getMorphClass(),
                            (string) $owner->getKey(),
                            $data,
                        );

                        return $record->refresh();
                    }),
                DeleteAction::make()
                    ->visible(fn (Model $record): bool => TicketTypeResource::canDelete($record))
                    ->using(function (Model $record): bool {
                        abort_unless(TicketTypeResource::canDelete($record), 403);

                        $owner = $this->getOwnerRecord();

                        return app(TicketTypeApi::class)->deleteTicketType(
                            (string) $record->getKey(),
                            $owner->getMorphClass(),
                            (string) $owner->getKey(),
                        );
                    }),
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
