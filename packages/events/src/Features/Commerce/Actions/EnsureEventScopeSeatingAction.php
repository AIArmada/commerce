<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Commerce\Actions;

use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\Events\Contracts\EventSeatingDriver;
use AIArmada\Events\Exceptions\InconsistentSeatingModeException;
use AIArmada\Seating\Contracts\SeatingMode;
use AIArmada\Ticketing\Features\TicketTypes\Api\TicketTypeApi;
use Illuminate\Database\Eloquent\Model;

final readonly class EnsureEventScopeSeatingAction
{
    public function __construct(
        private EventSeatingDriver $seating,
        private TicketTypeApi $ticketTypes,
    ) {}

    /**
     * @param  list<string>  $ticketTypeIds
     */
    public function handle(string $scopeType, string $scopeId, array $ticketTypeIds): void
    {
        if ($ticketTypeIds === []) {
            return;
        }

        $ticketTypeClass = ModelClassGuard::assertModelClass($this->ticketTypes->ticketTypeModelClass());
        $requiresSeating = $ticketTypeClass::query()
            ->whereKey($ticketTypeIds)
            ->get()
            ->first(static function (Model $ticketType): bool {
                $seatingMode = $ticketType->getAttribute('seating_mode');

                return $seatingMode instanceof SeatingMode && $seatingMode->requiresAllocation();
            });

        if (! $requiresSeating instanceof Model) {
            return;
        }

        if (! $this->seating->hasActiveSeatMap($scopeType, $scopeId)) {
            throw new InconsistentSeatingModeException(
                'Seating mode is set but no active seat map exists for the event scope.',
            );
        }
    }
}
