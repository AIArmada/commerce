<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Catalog\Actions;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Platform\EventWriteGuard;
use AIArmada\Seating\Features\Maps\Actions\ManageSeatMapAttachment;
use AIArmada\Seating\Features\Maps\Models\SeatMap;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final readonly class SyncEventSeatMapsAction
{
    public function __construct(private ManageSeatMapAttachment $attachments) {}

    /** @param list<string> $seatMapIds */
    public function handle(Event $event, array $seatMapIds): void
    {
        foreach ($seatMapIds as $id) {
            if (! Str::isUuid($id)) {
                throw ValidationException::withMessages(['seat_map_ids' => 'Select valid seat maps.']);
            }
        }

        $seatMapIds = array_values(array_unique($seatMapIds));
        $connection = $event->getConnection();

        if ((new SeatMap)->getConnection() !== $connection) {
            throw new RuntimeException('Seat maps and their event must share a database connection.');
        }

        $connection->transaction(function () use ($event, $seatMapIds): void {
            $locked = EventWriteGuard::findOrFail($event, lockForUpdate: true);

            if (! $locked instanceof Event) {
                throw new RuntimeException('The configured event model must extend the package event.');
            }

            $maps = OwnerUiScope::apply(SeatMap::query(), includeGlobal: false)
                ->where(fn (Builder $query): Builder => $query
                    ->whereIn('id', $seatMapIds)
                    ->orWhere(fn (Builder $attached): Builder => $attached
                        ->where('seatable_type', $locked->getMorphClass())
                        ->where('seatable_id', $locked->getKey())))
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($maps->whereIn('id', $seatMapIds)->count() !== count($seatMapIds)) {
                throw ValidationException::withMessages(['seat_map_ids' => 'One or more selected seat maps are unavailable.']);
            }

            foreach ($maps as $map) {
                if (in_array($map->id, $seatMapIds, true)) {
                    $this->attachments->attach($locked, $map->id);
                } else {
                    $this->attachments->detach($locked, $map->id);
                }
            }
        });
    }
}
