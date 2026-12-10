<?php

declare(strict_types=1);

namespace AIArmada\Seating\Features\Reservations\Actions;

use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Seating\Contracts\SeatingMode;
use AIArmada\Seating\Data\SeatSnapshot;
use AIArmada\Seating\Exceptions\InsufficientSeatsException;
use AIArmada\Seating\Features\Maps\Api\MapsApi;
use AIArmada\Seating\Features\Reservations\Models\SeatAllocation;
use AIArmada\Seating\Features\Reservations\Models\SeatHold;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use InvalidArgumentException;

final readonly class EnsureSeatHoldAction
{
    public function __construct(private MapsApi $maps) {}

    /**
     * @param  array<int, string>  $categoryPreferences
     * @return Collection<int, SeatHold>
     */
    public function handle(
        string $mapId,
        int $quantity,
        SeatingMode $mode,
        ?string $heldByType = null,
        ?string $heldById = null,
        ?string $reference = null,
        array $categoryPreferences = [],
    ): Collection {
        if ($quantity <= 0 || ! $mode->requiresSeatAllocation()) {
            return new Collection;
        }

        if (($heldByType === null) !== ($heldById === null)) {
            throw new InvalidArgumentException('Held-by type and id must both be present or both be null.');
        }

        $config = SeatHold::ownerScopeConfig();
        $owner = $config->enabled ? OwnerContext::resolveConfigured($config) : null;

        if ($config->enabled) {
            OwnerContext::assertResolvedOrExplicitGlobal(
                $owner,
                'Seat hold creation requires an owner context when seating owner mode is enabled. Use OwnerContext::withOwner($owner, ...) or OwnerContext::withOwner(null, ...) for explicit global holds.',
            );
        }

        return (new SeatHold)->getConnection()->transaction(function () use ($mapId, $quantity, $heldByType, $heldById, $reference, $categoryPreferences, $owner): Collection {
            $map = $this->maps->lockActiveMap($mapId);

            if ($map === null) {
                throw (new ModelNotFoundException)->setModel(ModelClassGuard::assertModelClass($this->maps->seatMapModelClass()), [$mapId]);
            }

            $ttlMinutes = max(1, (int) config('seating.holds.ttl_minutes', 15));
            $expiresAt = CarbonImmutable::now()->addMinutes($ttlMinutes);
            $seats = $this->selectSeats($map->id, $quantity, $categoryPreferences);

            if ($seats->count() < $quantity) {
                throw new InsufficientSeatsException(
                    "Could not hold {$quantity} seats; only {$seats->count()} available."
                );
            }

            return $this->createHolds($seats, $expiresAt, $heldByType, $heldById, $reference, $owner);
        });
    }

    /**
     * @param  array<int, string>  $preferences
     * @return Collection<int, SeatSnapshot>
     */
    private function selectSeats(string $mapId, int $quantity, array $preferences): Collection
    {
        $excludedSeatIds = [];
        $verified = new Collection;

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $candidates = new Collection($this->maps->lockSeatCandidates(
                mapId: $mapId,
                limit: $quantity - $verified->count(),
                categoryPreferences: $preferences,
                excludedSeatIds: $excludedSeatIds,
            ));

            if ($candidates->isEmpty()) {
                break;
            }

            $candidateIds = $candidates->map(fn (SeatSnapshot $seat): string => $seat->id)->all();

            $heldSeatIds = SeatHold::query()
                ->withoutOwnerScope()
                ->whereIn('seat_id', $candidateIds)
                ->where('expires_at', '>', CarbonImmutable::now())
                ->whereNull('converted_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->pluck('seat_id')
                ->all();

            $allocatedSeatIds = SeatAllocation::query()
                ->withoutOwnerScope()
                ->whereIn('seat_id', $candidateIds)
                ->where('status', 'active')
                ->orderBy('id')
                ->lockForUpdate()
                ->pluck('seat_id')
                ->all();

            $unavailable = array_fill_keys([...$heldSeatIds, ...$allocatedSeatIds], true);
            $fresh = $candidates->reject(fn (SeatSnapshot $seat): bool => isset($unavailable[$seat->id]))->values();
            $verified = $verified->concat($fresh)->unique('id')->values();

            if ($verified->count() >= $quantity) {
                return $verified->take($quantity)->values();
            }

            $excludedSeatIds = array_values(array_unique([
                ...$excludedSeatIds,
                ...$candidateIds,
            ]));
        }

        return $verified;
    }

    /**
     * @param  Collection<int, SeatSnapshot>  $seats
     * @return Collection<int, SeatHold>
     */
    private function createHolds(
        Collection $seats,
        CarbonImmutable $expiresAt,
        ?string $heldByType,
        ?string $heldById,
        ?string $reference,
        ?Model $owner,
    ): Collection {
        $now = Carbon::instance(CarbonImmutable::now());
        /** @var Collection<int, SeatHold> $holds */
        $holds = new Collection;

        foreach ($seats as $seat) {
            $hold = new SeatHold;
            $hold->setUniqueIds();
            $hold->seat_id = $seat->id;
            $hold->held_by_type = $heldByType;
            $hold->held_by_id = $heldById;
            $hold->reference = $reference;
            $hold->expires_at = $expiresAt;
            $hold->created_at = $now;
            $hold->updated_at = $now;

            if ($owner !== null) {
                $hold->assignOwner($owner);
            }

            $holds->push($hold);
        }

        $rows = [];

        foreach ($holds as $hold) {
            $rows[] = $hold->getAttributes();
        }

        SeatHold::query()->insert($rows);

        foreach ($holds as $hold) {
            $hold->exists = true;
            $hold->wasRecentlyCreated = true;
            $hold->syncOriginal();
        }

        return $holds;
    }
}
