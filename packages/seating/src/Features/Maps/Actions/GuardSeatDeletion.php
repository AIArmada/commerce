<?php

declare(strict_types=1);

namespace AIArmada\Seating\Features\Maps\Actions;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Seating\Features\Maps\Models\Seat;
use AIArmada\Seating\Features\Maps\Models\SeatMap;
use AIArmada\Seating\Features\Maps\Models\SeatSection;
use Illuminate\Auth\Access\AuthorizationException;
use LogicException;

final readonly class GuardSeatDeletion
{
    public function __construct(
        private SeatMapReservationGuard $reservationGuard,
    ) {}

    public function handle(Seat $seat): void
    {
        if (! OwnerUiScope::canMutateRecord($seat)) {
            throw new AuthorizationException('The seat is not writable in the current owner scope.');
        }

        $connection = $seat->getConnection();
        if ($connection->transactionLevel() === 0 || (new SeatMap)->getConnection() !== $connection || (new SeatSection)->getConnection() !== $connection || (new Seat)->getConnection() !== $connection) {
            throw new LogicException('Seat deletion requires a shared database transaction.');
        }

        $section = SeatSection::query()->whereKey($seat->getRawOriginal('seat_section_id'))->firstOrFail();
        SeatMap::query()->whereKey($section->seat_map_id)->lockForUpdate()->firstOrFail();

        $locked = OwnerUiScope::apply(Seat::query(), includeGlobal: false)
            ->whereKey($seat->getKey())
            ->where('seat_section_id', $section->getKey())
            ->lockForUpdate()
            ->firstOrFail();

        SeatSection::query()
            ->whereKey($section->getKey())
            ->where('seat_map_id', $section->seat_map_id)
            ->lockForUpdate()
            ->firstOrFail();

        $this->reservationGuard->assertSeatUnused($locked);
    }
}
