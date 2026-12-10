<?php

declare(strict_types=1);

namespace AIArmada\Ticketing\Features\Passes\Api;

use AIArmada\Seating\Contracts\SeatingMode;

final readonly class PassSeatingData
{
    public function __construct(
        public string $id,
        public string $morphType,
        public ?string $passNo,
        public ?string $connectionName,
        public ?string $sessionId,
        public ?string $occurrenceId,
        public ?string $ticketableType,
        public ?string $ticketableId,
        public ?string $ticketTypeId,
        public ?SeatingMode $seatingMode,
    ) {}
}
