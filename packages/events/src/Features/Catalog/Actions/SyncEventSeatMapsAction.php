<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Catalog\Actions;

use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Platform\EventWriteGuard;
use AIArmada\Seating\Features\Maps\Api\MapsApi;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final readonly class SyncEventSeatMapsAction
{
    public function __construct(private MapsApi $seatMaps) {}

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

        $seatMapClass = ModelClassGuard::assertModelClass($this->seatMaps->seatMapModelClass());

        if ((new $seatMapClass)->getConnection() !== $connection) {
            throw new RuntimeException('Seat maps and their event must share a database connection.');
        }

        $connection->transaction(function () use ($event, $seatMapIds): void {
            $locked = EventWriteGuard::findOrFail($event, lockForUpdate: true);

            if (! $locked instanceof Event) {
                throw new RuntimeException('The configured event model must extend the package event.');
            }

            $maps = $this->seatMaps->lockSeatMapsForHostSync(
                $seatMapIds,
                $locked->getMorphClass(),
                (string) $locked->getKey(),
            );

            $selectedCount = 0;

            foreach ($maps as $map) {
                if (in_array($map->id, $seatMapIds, true)) {
                    $selectedCount++;
                }
            }

            if ($selectedCount !== count($seatMapIds)) {
                throw ValidationException::withMessages(['seat_map_ids' => 'One or more selected seat maps are unavailable.']);
            }

            $host = new RecordReference($locked->getMorphClass(), (string) $locked->getKey());

            foreach ($maps as $map) {
                if (in_array($map->id, $seatMapIds, true)) {
                    $this->seatMaps->attachSeatMapToHost($host, $map->id);
                } else {
                    $this->seatMaps->detachSeatMapFromHost($host, $map->id);
                }
            }
        });
    }
}
