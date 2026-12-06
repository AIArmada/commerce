<?php

declare(strict_types=1);

namespace AIArmada\Ticketing\Features\TicketTypes\Actions;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Seating\Features\Maps\Models\SeatMap;
use AIArmada\Seating\Features\Maps\Models\SeatSection;
use AIArmada\Ticketing\Features\TicketTypes\Models\TicketType;
use AIArmada\Ticketing\Features\TicketTypes\Models\TicketTypeSeatingOption;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use RuntimeException;

final readonly class AttachTicketTypeSeatSection
{
    public function handle(Model $ticketable, Model $host, string $ticketTypeId, string $mapId, string $sectionId, ?int $allowedQuantity = null): void
    {
        $connection = (new TicketType)->getConnection();

        if ($ticketable->getConnection() !== $connection || $host->getConnection() !== $connection || (new SeatMap)->getConnection() !== $connection || (new SeatSection)->getConnection() !== $connection || (new TicketTypeSeatingOption)->getConnection() !== $connection) {
            throw new InvalidArgumentException('Ticket seating options require a shared database connection.');
        }

        $connection->transaction(function () use ($ticketable, $host, $ticketTypeId, $mapId, $sectionId, $allowedQuantity): void {
            if (! $ticketable->exists || ! $host->exists || ! OwnerUiScope::canMutateHost($ticketable) || ! OwnerUiScope::canMutateHost($host)) {
                throw new InvalidArgumentException('The ticketable or seating host is not writable.');
            }

            OwnerUiScope::apply(SeatMap::query(), includeGlobal: false)->forHost($host)->whereKey($mapId)->lockForUpdate()->firstOrFail();
            OwnerUiScope::apply(SeatSection::query(), includeGlobal: false)->whereKey($sectionId)->where('seat_map_id', $mapId)->lockForUpdate()->firstOrFail();
            OwnerUiScope::apply(TicketType::query(), includeGlobal: false)->where('ticketable_type', $ticketable->getMorphClass())->where('ticketable_id', $ticketable->getKey())->whereKey($ticketTypeId)->lockForUpdate()->firstOrFail();
            OwnerUiScope::resolveOwner(TicketTypeSeatingOption::class);

            $option = OwnerUiScope::apply(TicketTypeSeatingOption::query(), includeGlobal: false)->firstOrNew([
                'ticket_type_id' => $ticketTypeId,
                'seat_section_id' => $sectionId,
            ]);
            $option->fill(['included_quantity' => 1, 'allowed_quantity' => $allowedQuantity]);

            if (! $option->save()) {
                throw new RuntimeException('Ticket seating option persistence was cancelled.');
            }
        });
    }
}
