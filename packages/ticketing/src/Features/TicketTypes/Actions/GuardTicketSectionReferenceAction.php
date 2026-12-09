<?php

declare(strict_types=1);

namespace AIArmada\Ticketing\Features\TicketTypes\Actions;

use AIArmada\Ticketing\Features\TicketTypes\Models\TicketTypeSeatingOption;
use Illuminate\Auth\Access\AuthorizationException;
use LogicException;

final readonly class GuardTicketSectionReferenceAction
{
    public function handle(TicketTypeSeatingOption $option): void
    {
        if ($option->seat_section_id === null || ($option->exists && ! $option->isDirty('seat_section_id'))) {
            return;
        }

        $connection = $option->getConnection();
        $section = $option->section();

        if ($section->getRelated()->getConnection() !== $connection || $connection->transactionLevel() === 0) {
            throw new LogicException('Ticket seating option and section must share an active database transaction.');
        }

        if ($section->lockForUpdate()->first(['id']) === null) {
            throw new AuthorizationException('The section relation is not accessible in the current owner scope.');
        }
    }
}
