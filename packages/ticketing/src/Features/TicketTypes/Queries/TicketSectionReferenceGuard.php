<?php

declare(strict_types=1);

namespace AIArmada\Ticketing\Features\TicketTypes\Queries;

use AIArmada\CommerceSupport\Support\OwnerScope;
use AIArmada\Seating\Features\Maps\Api\SeatSectionReferenceGuard;
use AIArmada\Seating\Features\Maps\Models\SeatSection;
use AIArmada\Ticketing\Features\TicketTypes\Models\TicketTypeSeatingOption;
use Illuminate\Validation\ValidationException;
use LogicException;

final class TicketSectionReferenceGuard implements SeatSectionReferenceGuard
{
    public function assertUnreferenced(array $sectionIds): void
    {
        if ($sectionIds === []) {
            return;
        }

        $connection = (new SeatSection)->getConnection();

        if ($connection !== (new TicketTypeSeatingOption)->getConnection() || $connection->transactionLevel() === 0) {
            throw new LogicException('Ticket section checks require a shared database transaction.');
        }

        if (TicketTypeSeatingOption::query()->withoutGlobalScope(OwnerScope::class)->whereIn('seat_section_id', $sectionIds)->exists()) {
            throw ValidationException::withMessages(['seat_map_ids' => 'The seat map is referenced by ticket seating options.']);
        }
    }
}
