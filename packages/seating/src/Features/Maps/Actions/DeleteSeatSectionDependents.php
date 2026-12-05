<?php

declare(strict_types=1);

namespace AIArmada\Seating\Features\Maps\Actions;

use AIArmada\Seating\Features\Maps\Models\Seat;
use AIArmada\Seating\Features\Maps\Models\SeatMap;
use AIArmada\Seating\Features\Maps\Models\SeatSection;
use AIArmada\Seating\Features\Reservations\Api\ReservationsApi;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use LogicException;

final readonly class DeleteSeatSectionDependents
{
    public function __construct(private ReservationsApi $reservations) {}

    public function handle(SeatSection $section): void
    {
        $section->getConnection()->transaction(function () use ($section): void {
            SeatMap::query()->whereKey($section->seat_map_id)->lockForUpdate()->firstOrFail();

            $seats = Seat::query()
                ->where('seat_section_id', $section->getKey())
                ->orderBy('seat_section_id')
                ->orderBy('row_number')
                ->orderBy('column_number')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $lockedSection = SeatSection::query()
                ->whereKey($section->getKey())
                ->lockForUpdate()
                ->first();

            if (! $lockedSection instanceof SeatSection) {
                return;
            }

            if (SeatSection::ownerScopeConfig()->enabled) {
                $this->assertSameOwner($lockedSection);
            }

            app(AssertSeatSectionsUnreferenced::class)->handle([(string) $lockedSection->getKey()]);

            $this->reservations->deleteForSection(
                sectionId: (string) $lockedSection->getKey(),
                seatIds: $seats->modelKeys(),
                ownerType: $lockedSection->owner_type,
                ownerId: $lockedSection->owner_id,
            );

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
