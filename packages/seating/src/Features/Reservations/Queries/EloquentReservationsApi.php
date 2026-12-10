<?php

declare(strict_types=1);

namespace AIArmada\Seating\Features\Reservations\Queries;

use AIArmada\Seating\Contracts\SeatingMode;
use AIArmada\Seating\Data\AllocationResult;
use AIArmada\Seating\Data\SeatSnapshot;
use AIArmada\Seating\Features\Maps\Api\MapsApi;
use AIArmada\Seating\Features\Reservations\Actions\ConvertHoldsToAllocationsAction;
use AIArmada\Seating\Features\Reservations\Actions\EnsureSeatHoldAction;
use AIArmada\Seating\Features\Reservations\Actions\EnsureSectionAllocationAction;
use AIArmada\Seating\Features\Reservations\Actions\ReleaseAllocationsAction;
use AIArmada\Seating\Features\Reservations\Api\ReservationsApi;
use AIArmada\Seating\Features\Reservations\Models\SeatAllocation;
use AIArmada\Seating\Features\Reservations\Models\SeatHold;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

final readonly class EloquentReservationsApi implements ReservationsApi
{
    public function __construct(
        private EnsureSeatHoldAction $ensureSeatHold,
        private ReleaseAllocationsAction $releaseAllocations,
        private MapsApi $maps,
        private EnsureSectionAllocationAction $ensureSectionAllocation,
        private ConvertHoldsToAllocationsAction $convertHolds,
    ) {}

    /** @return class-string<Model> */
    public function seatAllocationModelClass(): string
    {
        return SeatAllocation::class;
    }

    /** @return class-string<Model> */
    public function seatHoldModelClass(): string
    {
        return SeatHold::class;
    }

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

    /**
     * @param  array<int, string>  $seatIds
     * @return array<string, string>
     */
    public function seatOccupancy(array $seatIds, CarbonImmutable $now): array
    {
        if ($seatIds === []) {
            return [];
        }

        $held = SeatHold::query()
            ->withoutOwnerScope()
            ->whereIn('seat_id', $seatIds)
            ->where('expires_at', '>', $now)
            ->whereNull('converted_at')
            ->pluck('seat_id')
            ->all();

        $sold = SeatAllocation::query()
            ->withoutOwnerScope()
            ->whereIn('seat_id', $seatIds)
            ->where('status', 'active')
            ->pluck('seat_id')
            ->all();

        $statuses = [];

        foreach ($sold as $seatId) {
            $statuses[(string) $seatId] = 'sold';
        }

        foreach ($held as $seatId) {
            $statuses[(string) $seatId] = 'held';
        }

        return $statuses;
    }

    public function isSeatOccupied(string $seatId, CarbonImmutable $now): bool
    {
        return $this->seatOccupancy([$seatId], $now) !== [];
    }

    public function ensureSeatHolds(
        string $mapId,
        int $quantity,
        SeatingMode $mode,
        ?string $heldByType = null,
        ?string $heldById = null,
        ?string $reference = null,
    ): array {
        $holds = $this->ensureSeatHold->handle(
            mapId: $mapId,
            quantity: $quantity,
            mode: $mode,
            heldByType: $heldByType,
            heldById: $heldById,
            reference: $reference,
        );

        return array_values($holds
            ->map(static fn (SeatHold $hold): string => (string) $hold->getKey())
            ->all());
    }

    public function ensureSectionAllocation(string $sectionId, string $allocToType, string $allocToId, ?string $reference = null): string
    {
        $allocation = $this->ensureSectionAllocation->handle(
            sectionId: $sectionId,
            allocToType: $allocToType,
            allocToId: $allocToId,
            reference: $reference,
        );

        return (string) $allocation->getKey();
    }

    public function convertHoldsToAllocations(array $holdIds, string $allocToType, string $allocToId, ?string $reference = null): array
    {
        $positions = array_flip($holdIds);

        $holds = SeatHold::query()
            ->whereKey($holdIds)
            ->get()
            ->sortBy(static fn (SeatHold $hold): int => $positions[(string) $hold->getKey()] ?? PHP_INT_MAX)
            ->values();

        $allocations = $this->convertHolds->handle(
            holds: $holds,
            allocToType: $allocToType,
            allocToId: $allocToId,
            reference: $reference,
        );

        return array_values($allocations
            ->map(static fn (SeatAllocation $allocation): string => (string) $allocation->getKey())
            ->all());
    }
}
