<?php

declare(strict_types=1);

namespace AIArmada\Seating\Features\Maps\Actions;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Seating\Features\Maps\Models\SeatMap;
use AIArmada\Seating\Features\Maps\Models\SeatSection;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use LogicException;

final readonly class DeleteSeatMapDependents
{
    public function __construct(
        private SeatMapReservationGuard $reservationGuard,
    ) {}

    public function handle(SeatMap $seatMap): void
    {
        if (! OwnerUiScope::canMutateRecord($seatMap)) {
            throw new AuthorizationException('The seat map is not writable in the current owner scope.');
        }

        $connection = $seatMap->getConnection();
        if ((new SeatMap)->getConnection() !== $connection || (new SeatSection)->getConnection() !== $connection) {
            throw new LogicException('Seat-map deletion requires a shared database connection.');
        }

        $connection->transaction(function () use ($seatMap): void {
            $seatMap = OwnerUiScope::apply(SeatMap::query(), includeGlobal: false)->whereKey($seatMap->getKey())->lockForUpdate()->firstOrFail();

            if (SeatMap::ownerScopeConfig()->enabled) {
                $this->assertSameOwner($seatMap);
            }

            $this->reservationGuard->handle($seatMap, includeHistory: true);

            $sectionIds = SeatSection::query()
                ->where('seat_map_id', $seatMap->getKey())
                ->orderBy('id')
                ->pluck('id')
                ->all();

            if ($sectionIds === []) {
                return;
            }

            foreach (array_chunk($sectionIds, 500) as $chunk) {
                $sections = SeatSection::query()
                    ->whereKey($chunk)
                    ->orderBy('id')
                    ->get();

                foreach ($sections as $section) {
                    if ($section->delete() !== true) {
                        throw new LogicException('Seat-section deletion was cancelled.');
                    }
                }
            }
        });
    }

    private function assertSameOwner(SeatMap $seatMap): void
    {
        $mismatched = SeatSection::query()
            ->withoutOwnerScope()
            ->where('seat_map_id', $seatMap->getKey())
            ->where(function (Builder $query) use ($seatMap): Builder {
                if ($seatMap->owner_type === null && $seatMap->owner_id === null) {
                    return $query->whereNotNull('owner_type')->orWhereNotNull('owner_id');
                }

                return $query
                    ->where(fn (Builder $inner): Builder => $inner->whereNull('owner_type')->orWhereNull('owner_id'))
                    ->orWhere('owner_type', '!=', $seatMap->owner_type)
                    ->orWhere('owner_id', '!=', $seatMap->owner_id);
            })
            ->exists();

        if ($mismatched) {
            throw new AuthorizationException('The seat map has sections belonging to another owner.');
        }
    }
}
