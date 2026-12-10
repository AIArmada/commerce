<?php

declare(strict_types=1);

namespace AIArmada\Ticketing\Features\TicketTypes\Actions;

use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\Seating\Features\Maps\Api\MapsApi;
use AIArmada\Ticketing\Features\TicketTypes\Models\TicketType;
use AIArmada\Ticketing\Features\TicketTypes\Models\TicketTypeSeatingOption;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use RuntimeException;

final readonly class AttachTicketTypeSeatSection
{
    public function __construct(private MapsApi $maps) {}

    public function handle(Model $ticketable, Model $host, string $ticketTypeId, string $mapId, string $sectionId, ?int $allowedQuantity = null): void
    {
        $seatMapClass = ModelClassGuard::assertModelClass($this->maps->seatMapModelClass());
        $seatSectionClass = ModelClassGuard::assertModelClass($this->maps->seatSectionModelClass());
        $connection = (new TicketType)->getConnection();

        if ($ticketable->getConnection() !== $connection || $host->getConnection() !== $connection || (new $seatMapClass)->getConnection() !== $connection || (new $seatSectionClass)->getConnection() !== $connection || (new TicketTypeSeatingOption)->getConnection() !== $connection) {
            throw new InvalidArgumentException('Ticket seating options require a shared database connection.');
        }

        $connection->transaction(function () use ($ticketable, $host, $ticketTypeId, $mapId, $sectionId, $allowedQuantity, $seatSectionClass): void {
            if (! $ticketable->exists || ! $host->exists || ! OwnerUiScope::canMutateHost($ticketable) || ! OwnerUiScope::canMutateHost($host)) {
                throw new InvalidArgumentException('The ticketable or seating host is not writable.');
            }

            $this->maps->lockMapForHost($mapId, new RecordReference($host->getMorphClass(), (string) $host->getKey()));
            OwnerUiScope::apply($seatSectionClass::query(), includeGlobal: false)->whereKey($sectionId)->where('seat_map_id', $mapId)->lockForUpdate()->firstOrFail();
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
