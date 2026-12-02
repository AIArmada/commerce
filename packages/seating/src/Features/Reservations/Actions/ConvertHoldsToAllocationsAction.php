<?php

declare(strict_types=1);

namespace AIArmada\Seating\Features\Reservations\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Seating\Data\SeatSectionSnapshot;
use AIArmada\Seating\Data\SeatSnapshot;
use AIArmada\Seating\Enums\SeatStatus;
use AIArmada\Seating\Exceptions\SectionCapacityExceededException;
use AIArmada\Seating\Exceptions\StaleSeatHoldException;
use AIArmada\Seating\Features\Maps\Api\MapsApi;
use AIArmada\Seating\Features\Reservations\Models\SeatAllocation;
use AIArmada\Seating\Features\Reservations\Models\SeatHold;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use RuntimeException;

final readonly class ConvertHoldsToAllocationsAction
{
    public function __construct(private MapsApi $maps) {}

    /**
     * @param  iterable<SeatHold>  $holds
     * @return Collection<int, SeatAllocation>
     */
    public function handle(
        iterable $holds,
        string $allocToType,
        string $allocToId,
        ?string $reference = null,
    ): Collection {
        $requestedIds = [];

        foreach ($holds as $hold) {
            $requestedIds[] = (string) $hold->getKey();
        }

        $requestedIds = array_values(array_unique($requestedIds));

        if ($requestedIds === []) {
            return new Collection;
        }

        return (new SeatHold)->getConnection()->transaction(function () use ($requestedIds, $allocToType, $allocToId, $reference): Collection {
            $initialHolds = SeatHold::query()->whereKey($requestedIds)->get()->keyBy(fn (SeatHold $hold): string => (string) $hold->getKey());
            $missing = array_values(array_diff($requestedIds, $initialHolds->keys()->all()));

            if ($missing !== []) {
                throw (new ModelNotFoundException)->setModel(SeatHold::class, $missing);
            }

            $seatIds = $initialHolds->map(fn (SeatHold $hold): string => (string) $hold->seat_id)->unique()->sort()->values()->all();
            $initialSeats = collect($this->maps->seats($seatIds))->keyBy(fn (SeatSnapshot $seat): string => $seat->id);

            $sectionIds = $initialSeats
                ->map(fn (SeatSnapshot $seat): string => $seat->sectionId)
                ->unique()
                ->sort()
                ->values()
                ->all();
            $seats = collect($this->maps->lockSeats($seatIds))->keyBy(fn (SeatSnapshot $seat): string => $seat->id);

            foreach ($initialSeats as $seatId => $initialSeat) {
                $lockedSeat = $seats->get($seatId);

                if (! $lockedSeat instanceof SeatSnapshot || $lockedSeat->sectionId !== $initialSeat->sectionId) {
                    throw new StaleSeatHoldException('Seat hold targets changed while converting.');
                }
            }

            $sections = collect($this->maps->lockSections($sectionIds))->keyBy(fn (SeatSectionSnapshot $section): string => $section->id);

            $lockedHolds = SeatHold::query()
                ->whereKey($requestedIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy(fn (SeatHold $hold): string => (string) $hold->getKey());

            $lockedSeatIds = $lockedHolds->map(fn (SeatHold $hold): string => (string) $hold->seat_id)->unique()->sort()->values()->all();

            if ($lockedHolds->count() !== count($requestedIds) || $lockedSeatIds !== $seatIds) {
                throw new StaleSeatHoldException('Seat hold targets changed while converting.');
            }

            $activeAllocations = SeatAllocation::query()
                ->withoutOwnerScope()
                ->whereIn('seat_id', $seatIds)
                ->where('status', 'active')
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy(fn (SeatAllocation $allocation): string => (string) $allocation->seat_id);

            $sectionCounts = SeatAllocation::query()
                ->withoutOwnerScope()
                ->whereIn('seat_section_id', $sectionIds)
                ->where('status', 'active')
                ->selectRaw('seat_section_id, COUNT(*) as aggregate')
                ->groupBy('seat_section_id')
                ->pluck('aggregate', 'seat_section_id')
                ->map(fn (mixed $count): int => (int) $count)
                ->all();

            $now = CarbonImmutable::now();
            $allocations = [];
            foreach ($requestedIds as $holdId) {
                $hold = $lockedHolds->get($holdId);

                if (! $hold instanceof SeatHold || $hold->isConverted()) {
                    continue;
                }

                $seat = $seats->get((string) $hold->seat_id);
                $section = $seat instanceof SeatSnapshot ? $sections->get($seat->sectionId) : null;

                if (! $seat instanceof SeatSnapshot || ! $section instanceof SeatSectionSnapshot) {
                    throw new StaleSeatHoldException("SeatHold {$holdId} references an unavailable seat.");
                }

                if ($hold->isExpired() || $seat->status !== SeatStatus::Available->value) {
                    throw new StaleSeatHoldException("SeatHold {$holdId} is no longer eligible for conversion.");
                }

                $existing = $activeAllocations->get((string) $hold->seat_id);

                if ($existing instanceof SeatAllocation) {
                    if ($this->isSameTarget($existing, $allocToType, $allocToId, $hold)) {
                        continue;
                    }

                    throw new StaleSeatHoldException("SeatHold {$holdId} conflicts with an active allocation.");
                }

                $sectionId = $section->id;

                if (($sectionCounts[$sectionId] ?? 0) >= $section->capacity) {
                    throw new SectionCapacityExceededException(
                        "Section {$section->name} is at capacity ({$section->capacity})."
                    );
                }

                $allocation = new SeatAllocation([
                    'seat_id' => $hold->seat_id,
                    'seat_section_id' => $sectionId,
                    'allocated_to_type' => $allocToType,
                    'allocated_to_id' => $allocToId,
                    'reference' => $reference,
                    'allocated_at' => $now,
                    'status' => 'active',
                ]);

                if ($hold->owner_type !== null && $hold->owner_id !== null) {
                    $allocation->owner_type = $hold->owner_type;
                    $allocation->owner_id = $hold->owner_id;
                } elseif (SeatHold::ownerScopeConfig()->enabled && ! OwnerContext::isExplicitGlobal()) {
                    throw new AuthorizationException('Converting a global seat hold requires explicit global owner context.');
                }

                if (! $allocation->save()) {
                    throw new RuntimeException('Seat allocation persistence was cancelled.');
                }
                $activeAllocations->put((string) $hold->seat_id, $allocation);

                if (SeatHold::query()->whereKey($hold->getKey())->update(['converted_at' => $now]) !== 1) {
                    throw new StaleSeatHoldException('Seat hold conversion could not be persisted.');
                }

                $sectionCounts[$sectionId] = ($sectionCounts[$sectionId] ?? 0) + 1;
                $allocations[] = $allocation;
            }

            return new Collection($allocations);
        });
    }

    private function isSameTarget(SeatAllocation $allocation, string $type, string $id, SeatHold $hold): bool
    {
        return $allocation->allocated_to_type === $type
            && (string) $allocation->allocated_to_id === $id
            && $allocation->owner_type === $hold->owner_type
            && (string) $allocation->owner_id === (string) $hold->owner_id;
    }
}
