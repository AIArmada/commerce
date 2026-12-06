<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Venues\Actions;

use AIArmada\Events\Features\Venues\Models\EventLocation;
use AIArmada\Events\Features\Venues\Models\VenueSpaceType;
use AIArmada\Events\Platform\EventWriteGuard;
use AIArmada\Events\Platform\ModelResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final readonly class SyncEventLocationsAction
{
    /**
     * @param  list<string>  $spaceIds
     */
    public function sync(string $eventId, ?string $venueId = null, array $spaceIds = []): void
    {
        if ($venueId !== null && ! Str::isUuid($venueId)) {
            throw ValidationException::withMessages(['venue_id' => 'Select a valid venue.']);
        }

        foreach ($spaceIds as $spaceId) {
            if (! is_string($spaceId) || ! Str::isUuid($spaceId)) {
                throw ValidationException::withMessages(['space_ids' => 'Select valid spaces.']);
            }
        }

        $spaceIds = array_values(array_unique($spaceIds));

        DB::transaction(function () use ($eventId, $venueId, $spaceIds): void {
            EventWriteGuard::findOrFail($eventId, lockForUpdate: true);
            $this->replaceLocations($eventId, $venueId, $spaceIds);
        });
    }

    /** @param list<string> $spaceIds */
    private function replaceLocations(string $eventId, ?string $venueId, array $spaceIds): void
    {
        $existingSnapshots = EventLocation::query()
            ->where('event_id', $eventId)
            ->whereNull('event_occurrence_id')
            ->whereNull('event_session_id')
            ->whereNotNull('venue_space_id')
            ->pluck('space_name_snapshot', 'venue_space_id')
            ->all();

        $spaces = ModelResolver::venueSpaceClass()::query()
            ->whereKey($spaceIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id', 'name', 'space_type'])
            ->keyBy(fn (Model $space): string => (string) $space->getKey());

        if ($spaces->count() !== count($spaceIds)) {
            throw ValidationException::withMessages(['space_ids' => 'One or more selected spaces are unavailable.']);
        }

        if ($venueId !== null && ! ModelResolver::venueClass()::query()->whereKey($venueId)->exists()) {
            throw ValidationException::withMessages(['venue_id' => 'The selected venue is unavailable.']);
        }

        $spaceTypeIds = VenueSpaceType::query()
            ->whereIn('code', $spaces->pluck('space_type')->filter()->unique()->values())
            ->pluck('id', 'code')
            ->all();

        foreach (EventLocation::query()->where('event_id', $eventId)->whereNull('event_occurrence_id')->whereNull('event_session_id')->lazyById(200) as $location) {
            if (! $location->delete()) {
                throw new RuntimeException('Location deletion was vetoed.');
            }
        }

        if (($venueId !== null && $venueId !== '') || $spaceIds !== []) {
            $first = true;

            foreach ($spaceIds as $i => $spaceId) {
                $location = new EventLocation([
                    'event_id' => $eventId,
                    'event_occurrence_id' => null,
                    'event_session_id' => null,
                    'location_role' => $first ? 'primary' : 'additional',
                    'venue_id' => $first ? $venueId : null,
                    'venue_space_id' => $spaceId,
                    'venue_space_type_id' => isset($spaces[$spaceId])
                        ? ($spaceTypeIds[(string) $spaces[$spaceId]->getAttribute('space_type')] ?? null)
                        : null,
                    'space_name_snapshot' => array_key_exists($spaceId, $existingSnapshots)
                        ? $existingSnapshots[$spaceId]
                        : ($spaces[$spaceId] ?? null)?->getAttribute('name'),
                    'visibility' => 'public',
                    'status' => 'active',
                    'sort_order' => $i,
                ]);

                if (! $location->save()) {
                    throw new RuntimeException('Location save was vetoed.');
                }

                if (array_key_exists($spaceId, $existingSnapshots)) {
                    if (! $location->updateQuietly(['space_name_snapshot' => $existingSnapshots[$spaceId]])) {
                        throw new RuntimeException('Location snapshot save was vetoed.');
                    }
                }

                $first = false;
            }

            if ($first && $venueId !== null && $venueId !== '') {
                $location = new EventLocation([
                    'event_id' => $eventId,
                    'event_occurrence_id' => null,
                    'event_session_id' => null,
                    'location_role' => 'primary',
                    'venue_id' => $venueId,
                    'venue_space_id' => null,
                    'visibility' => 'public',
                    'status' => 'active',
                    'sort_order' => 0,
                ]);
                if (! $location->save()) {
                    throw new RuntimeException('Location save was vetoed.');
                }
            }
        }
    }
}
