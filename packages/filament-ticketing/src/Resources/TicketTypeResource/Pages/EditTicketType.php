<?php

declare(strict_types=1);

namespace AIArmada\FilamentTicketing\Resources\TicketTypeResource\Pages;

use AIArmada\FilamentTicketing\Actions\ValidateTicketableReference;
use AIArmada\FilamentTicketing\Resources\TicketTypeResource;
use AIArmada\Ticketing\Features\TicketTypes\Api\TicketTypeApi;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

final class EditTicketType extends EditRecord
{
    protected static string $resource = TicketTypeResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
        ];
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $modelClass = static::getResource()::getModel();

        abort_unless($record instanceof $modelClass && TicketTypeResource::canEdit($record), 403);

        $data = app(ValidateTicketableReference::class)->handle($data);

        app(TicketTypeApi::class)->updateTicketType(
            (string) $record->getKey(),
            (string) $data['ticketable_type'],
            (string) $data['ticketable_id'],
            $data,
        );

        return $record->refresh();
    }
}
