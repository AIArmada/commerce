<?php

declare(strict_types=1);

namespace AIArmada\Seating\Features\Maps\Actions;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Seating\Features\Maps\Models\Seat;
use AIArmada\Seating\Features\Maps\Models\SeatMap;
use AIArmada\Seating\Features\Maps\Models\SeatSection;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use LogicException;

final readonly class DeleteSeatSectionDependents
{
    public function __construct(
        private AssertSeatSectionsUnreferenced $sectionReferences,
        private SeatMapReservationGuard $reservationGuard,
    ) {}

    public function handle(SeatSection $section): void
    {
        $connection = $section->getConnection();

        if (! OwnerUiScope::canMutateRecord($section)) {
            throw new AuthorizationException('The seat section is not writable in the current owner scope.');
        }

        if ((new SeatMap)->getConnection() !== $connection || (new SeatSection)->getConnection() !== $connection || (new Seat)->getConnection() !== $connection) {
            throw new LogicException('Seat-section deletion requires a shared database connection.');
        }

        $connection->transaction(function () use ($section): void {
            $mapId = $section->getRawOriginal('seat_map_id');
            SeatMap::query()->whereKey($mapId)->lockForUpdate()->firstOrFail();

            $seats = Seat::query()
                ->where('seat_section_id', $section->getKey())
                ->orderBy('seat_section_id')
                ->orderBy('row_number')
                ->orderBy('column_number')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $lockedSection = OwnerUiScope::apply(SeatSection::query(), includeGlobal: false)
                ->whereKey($section->getKey())
                ->where('seat_map_id', $mapId)
                ->lockForUpdate()
                ->firstOrFail();

            if (SeatSection::ownerScopeConfig()->enabled) {
                $this->assertSameOwner($lockedSection);
            }

            $this->sectionReferences->handle([(string) $lockedSection->getKey()]);

            $this->reservationGuard->assertSectionUnused($lockedSection);

            foreach ($seats as $seat) {
                if ($seat->delete() !== true) {
                    throw new LogicException('Seat deletion was cancelled.');
                }
            }
        });
    }

    private function assertSameOwner(SeatSection $section): void
    {
        $mismatched = Seat::query()
            ->withoutOwnerScope()
            ->where('seat_section_id', $section->getKey())
            ->where(function (Builder $query) use ($section): Builder {
                if ($section->owner_type === null && $section->owner_id === null) {
                    return $query->whereNotNull('owner_type')->orWhereNotNull('owner_id');
                }

                return $query
                    ->where(fn (Builder $inner): Builder => $inner->whereNull('owner_type')->orWhereNull('owner_id'))
                    ->orWhere('owner_type', '!=', $section->owner_type)
                    ->orWhere('owner_id', '!=', $section->owner_id);
            })
            ->exists();

        if ($mismatched) {
            throw new AuthorizationException('The seat section has seats belonging to another owner.');
        }
    }
}
