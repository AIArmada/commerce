<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Commerce\Actions;

use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\Events\Contracts\EventSeatingDriver;
use AIArmada\Seating\Contracts\SeatingMode;
use AIArmada\Ticketing\Features\TicketTypes\Api\TicketTypeApi;
use Illuminate\Database\Eloquent\Model;

final readonly class EnsureCartSeatHoldAction
{
    public function __construct(
        private EventSeatingDriver $seating,
        private TicketTypeApi $ticketTypes,
    ) {}

    /**
     * @return list<string>
     */
    public function handle(
        string $ticketTypeId,
        string $scopeType,
        string $scopeId,
        int $quantity,
        ?string $heldByType = null,
        ?string $heldById = null,
    ): array {
        $ticketTypeClass = ModelClassGuard::assertModelClass($this->ticketTypes->ticketTypeModelClass());
        $ticketType = $ticketTypeClass::query()->find($ticketTypeId);

        if (! $ticketType instanceof Model) {
            return [];
        }

        $seatingMode = $ticketType->getAttribute('seating_mode');

        if (! $seatingMode instanceof SeatingMode
            || ! $seatingMode->requiresAllocation()
            || $seatingMode === SeatingMode::GeneralAdmission) {
            return [];
        }

        return $this->seating->holdSeats(
            scopeType: $scopeType,
            scopeId: $scopeId,
            seatingMode: $seatingMode->value,
            quantity: $quantity,
            heldByType: $heldByType,
            heldById: $heldById,
        );
    }
}
