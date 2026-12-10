<?php

declare(strict_types=1);

namespace AIArmada\Seating\Features\Maps\Actions;

use AIArmada\CommerceSupport\Support\OwnerScope;
use AIArmada\Seating\Features\Maps\Models\Seat;
use AIArmada\Seating\Features\Maps\Models\SeatMap;
use AIArmada\Seating\Features\Maps\Models\SeatSection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use LogicException;

final readonly class SeatMapReservationGuard
{
    public function __construct(
        private AssertSeatSectionsUnreferenced $sectionReferences,
    ) {}

    public function assertSeatUnused(Seat $seat): void
    {
        $this->assertTransaction($seat);

        if ($seat->holds()->withoutGlobalScope(OwnerScope::class)->exists() || $seat->allocations()->withoutGlobalScope(OwnerScope::class)->exists()) {
            throw ValidationException::withMessages(['seat_map_ids' => 'The seat has reservations that prevent deletion.']);
        }
    }

    public function assertSectionUnused(SeatSection $section): void
    {
        $this->assertTransaction($section);

        if ($section->allocations()->withoutGlobalScope(OwnerScope::class)->exists()
            || Seat::query()->withoutGlobalScope(OwnerScope::class)->where('seat_section_id', $section->getKey())
                ->where(fn (Builder $query): Builder => $query
                    ->whereHas('holds', fn (Builder $holds): Builder => $holds->withoutGlobalScope(OwnerScope::class))
                    ->orWhereHas('allocations', fn (Builder $allocations): Builder => $allocations->withoutGlobalScope(OwnerScope::class)))->exists()) {
            throw ValidationException::withMessages(['seat_map_ids' => 'The seat section has reservations that prevent deletion.']);
        }
    }

    private function assertTransaction(Seat | SeatSection $record): void
    {
        $connection = $record->getConnection();
        if ($connection->transactionLevel() === 0 || (new Seat)->getConnection() !== $connection || (new SeatSection)->getConnection() !== $connection) {
            throw new LogicException('Seating reservation checks require a shared database transaction.');
        }
    }

    public function handle(SeatMap $map, bool $includeHistory): void
    {
        $connection = $map->getConnection();

        if ($connection->transactionLevel() === 0 || (new Seat)->getConnection() !== $connection || (new SeatSection)->getConnection() !== $connection) {
            throw new LogicException('Seat-map reservation checks require a shared database transaction.');
        }

        $sectionIds = SeatSection::query()
            ->withoutGlobalScope(OwnerScope::class)
            ->where('seat_map_id', $map->getKey())
            ->orderBy('id')
            ->pluck('id')
            ->all();

        $seats = Seat::query()
            ->withoutGlobalScope(OwnerScope::class)
            ->whereIn('seat_section_id', $sectionIds);

        $seats->clone()
            ->orderBy('seat_section_id')
            ->orderBy('row_number')
            ->orderBy('column_number')
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id']);

        $sections = SeatSection::query()
            ->withoutGlobalScope(OwnerScope::class)
            ->whereKey($sectionIds);

        $sections->clone()->orderBy('id')->lockForUpdate()->get(['id']);

        $this->sectionReferences->handle(array_values(array_map(strval(...), $sectionIds)));

        $holds = static fn (Builder $query): Builder => $query
            ->withoutGlobalScope(OwnerScope::class)
            ->when(! $includeHistory, fn (Builder $active): Builder => $active->whereNull('converted_at')->where('expires_at', '>', now()));
        $allocations = static fn (Builder $query): Builder => $query
            ->withoutGlobalScope(OwnerScope::class)
            ->when(! $includeHistory, fn (Builder $active): Builder => $active->where('status', 'active'));

        if ($seats->where(fn (Builder $query): Builder => $query
            ->whereHas('holds', $holds)
            ->orWhereHas('allocations', $allocations))->exists()
            || $sections->whereHas('allocations', $allocations)->exists()) {
            throw ValidationException::withMessages(['seat_map_ids' => 'The seat map has reservations that prevent this operation.']);
        }
    }
}
