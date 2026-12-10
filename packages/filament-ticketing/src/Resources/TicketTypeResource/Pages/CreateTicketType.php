<?php

declare(strict_types=1);

namespace AIArmada\FilamentTicketing\Resources\TicketTypeResource\Pages;

use AIArmada\FilamentTicketing\Actions\ValidateTicketableReference;
use AIArmada\FilamentTicketing\Resources\TicketTypeResource;
use AIArmada\Ticketing\Features\TicketTypes\Api\TicketTypeApi;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

final class CreateTicketType extends CreateRecord
{
    protected static string $resource = TicketTypeResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        abort_unless(TicketTypeResource::canCreate(), 403);

        $data = app(ValidateTicketableReference::class)->handle($data);

        $ticketType = app(TicketTypeApi::class)->createTicketType(
            (string) $data['ticketable_type'],
            (string) $data['ticketable_id'],
            $data,
        );
        $model = static::getResource()::getModel();

        return $model::query()->findOrFail($ticketType->id);
    }
}
