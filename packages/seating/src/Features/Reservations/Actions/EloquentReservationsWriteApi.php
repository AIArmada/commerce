<?php

declare(strict_types=1);

namespace AIArmada\Seating\Features\Reservations\Actions;

use AIArmada\Seating\Contracts\SeatingMode;
use AIArmada\Seating\Data\AllocationResult;
use AIArmada\Seating\Data\SeatSnapshot;
use AIArmada\Seating\Features\Maps\Api\MapsApi;
use AIArmada\Seating\Features\Reservations\Api\ReservationsWriteApi;

final readonly class EloquentReservationsWriteApi implements ReservationsWriteApi
{
    public function __construct(
        private EnsureSeatHoldAction $ensureSeatHold,
        private ReleaseAllocationsAction $releaseAllocations,
        private MapsApi $maps,
    ) {}

    public function allocateHolds(
        string $mapId,
        int $quantity,
        SeatingMode $mode,
        ?string $heldByType = null,
        ?string $heldById = null,
        ?string $reference = null,
        array $categoryPreferences = [],
    ): array {
        $holds = $this->ensureSeatHold->handle(
            mapId: $mapId,
            quantity: $quantity,
            mode: $mode,
            heldByType: $heldByType,
            heldById: $heldById,
            reference: $reference,
            categoryPreferences: $categoryPreferences,
        );

        if ($holds->isEmpty()) {
            return [];
        }

        $seats = collect($this->maps->seats($holds->pluck('seat_id')->all()))
            ->keyBy(fn (SeatSnapshot $seat): string => $seat->id);

        $results = [];

        foreach ($holds as $hold) {
            $seat = $seats->get((string) $hold->seat_id);

            if (! $seat instanceof SeatSnapshot) {
                continue;
            }

            $results[] = new AllocationResult(
                seatId: $seat->id,
                sectionCode: $seat->sectionCode,
                rowLabel: $seat->rowLabel,
                seatLabel: $seat->seatLabel,
                category: $seat->category,
                holdId: (string) $hold->getKey(),
            );
        }

        return $results;
    }

    public function releaseAllocations(string $allocToType, string $allocToId, ?string $reason = null): int
    {
        return $this->releaseAllocations->handle($allocToType, $allocToId, reason: $reason);
    }
}
