<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Venues\Actions;

use AIArmada\Events\Features\Venues\Api\EventLocationSelection;
use AIArmada\Events\Features\Venues\Models\EventLocation;
use AIArmada\Events\Features\Venues\Models\VenueSpaceType;
use AIArmada\Events\Platform\EventScopeWriteLock;
use AIArmada\Events\Platform\EventWriteGuard;
use AIArmada\Events\Platform\ModelResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final readonly class SyncEventLocationsAction
{
    public function __construct(private EventScopeWriteLock $lock) {}

    /** @param list<string> $spaceIds */
    public function sync(string $eventId, ?string $venueId = null, array $spaceIds = []): void
    {
        if ($venueId !== null && ! Str::isUuid($venueId)) {
            throw ValidationException::withMessages(['venue_id' => 'Select a valid venue.']);
        }

        foreach ($spaceIds as $spaceId) {
            if (! Str::isUuid($spaceId)) {
                throw ValidationException::withMessages(['space_ids' => 'Select valid spaces.']);
            }
        }

        $selections = [];
        foreach (array_values(array_unique($spaceIds)) as $spaceId) {
            $selections[] = new EventLocationSelection($venueId, $spaceId);
        }

        if ($selections === [] && $venueId !== null) {
            $selections[] = new EventLocationSelection($venueId, null);
        }

        $this->syncScope(EventWriteGuard::findOrFail($eventId), $selections);
    }

    /** @param list<EventLocationSelection> $selections */
    public function syncScope(Model $scope, array $selections, ?Model $locationable = null): void
    {
        if (count($selections) > 100) {
            throw ValidationException::withMessages(['space_ids' => 'Too many selected spaces.']);
        }

        $spaceIds = [];
        $venueIds = [];

        foreach ($selections as $selection) {
            if ($selection->spaceId !== null) {
                if (in_array($selection->spaceId, $spaceIds, true)) {
                    throw ValidationException::withMessages(['space_ids' => 'Select each space once.']);
                }

                $spaceIds[] = $selection->spaceId;
            }

            if ($selection->venueId !== null) {
                $venueIds[] = $selection->venueId;
            }
        }

        $venueIds = array_values(array_unique($venueIds));
        $connection = $scope->getConnection();
        $spaceClass = ModelResolver::venueSpaceClass();
        $venueClass = ModelResolver::venueClass();

        foreach ([$spaceClass, $venueClass, EventLocation::class, VenueSpaceType::class] as $class) {
            if ((new $class)->getConnection() !== $connection) {
                throw new RuntimeException('Event locations require a shared database connection.');
            }
        }

        if ($locationable !== null && (! $locationable->exists || $locationable->getConnection() !== $connection)) {
            throw new RuntimeException('Event location requires a persisted locationable on the same connection.');
        }

        $connection->transaction(function () use ($scope, $selections, $locationable, $spaceIds, $venueIds, $spaceClass, $venueClass): void {
            $resolved = $this->lock->handle($scope);
            $key = [
                'event_id' => $resolved['event_id'],
                'event_occurrence_id' => $resolved['occurrence_id'],
                'event_session_id' => $resolved['session_id'],
            ];

            $spaces = $spaceClass::query()->whereKey($spaceIds)->orderBy('id')->lockForUpdate()->get(['id', 'name', 'space_type', 'venue_id'])->keyBy(fn (Model $space): string => (string) $space->getKey());

            if ($spaces->count() !== count($spaceIds)) {
                throw ValidationException::withMessages(['space_ids' => 'One or more selected spaces are unavailable.']);
            }

            foreach ($selections as $selection) {
                if ($selection->spaceId === null) {
                    continue;
                }

                $space = $spaces->get($selection->spaceId);

                if (! $space instanceof Model) {
                    throw ValidationException::withMessages(['space_ids' => 'One or more selected spaces are unavailable.']);
                }

                $spaceVenueId = $space->getAttribute('venue_id');
                $spaceVenueId = is_string($spaceVenueId) && $spaceVenueId !== '' ? $spaceVenueId : null;

                if ($spaceVenueId !== $selection->venueId) {
                    throw ValidationException::withMessages(['space_ids' => 'One or more selected spaces do not belong to the selected venue.']);
                }
            }

            if (count($venueClass::query()->whereKey($venueIds)->orderBy('id')->lockForUpdate()->pluck('id')->all()) !== count($venueIds)) {
                throw ValidationException::withMessages(['venue_id' => 'The selected venue is unavailable.']);
            }

            if ($locationable !== null && ! $locationable->newQuery()->whereKey($locationable->getKey())->exists()) {
                throw ValidationException::withMessages(['location' => 'The selected location is unavailable.']);
            }

            $typeIds = VenueSpaceType::query()->whereIn('code', $spaces->pluck('space_type')->filter()->unique()->values())->pluck('id', 'code')->all();
            $rows = EventLocation::query()->where($key)->orderBy('id')->lockForUpdate()->get();
            $snapshots = $rows->whereNotNull('venue_space_id')->pluck('space_name_snapshot', 'venue_space_id')->all();
            $retained = [];

            foreach ($selections as $index => $selection) {
                $row = $rows->first(static fn (EventLocation $candidate): bool => $candidate->venue_space_id === $selection->spaceId
                    && $candidate->venue_id === $selection->venueId
                    && $candidate->locationable_type === $locationable?->getMorphClass()
                    && $candidate->locationable_id === ($locationable === null ? null : (string) $locationable->getKey())
                    && ! in_array($candidate->id, $retained, true)) ?? new EventLocation($key);
                $space = $selection->spaceId === null ? null : $spaces->get($selection->spaceId);
                $row->fill([
                    'location_role' => $index === 0 ? 'primary' : 'additional',
                    'locationable_type' => $locationable?->getMorphClass(),
                    'locationable_id' => $locationable?->getKey(),
                    'venue_id' => $selection->venueId,
                    'venue_space_id' => $selection->spaceId,
                    'venue_space_type_id' => $space === null ? null : ($typeIds[(string) $space->getAttribute('space_type')] ?? null),
                    'space_name_snapshot' => $selection->spaceId !== null && array_key_exists($selection->spaceId, $snapshots)
                        ? $snapshots[$selection->spaceId]
                        : $space?->getAttribute('name'),
                    'visibility' => 'public',
                    'status' => 'active',
                    'sort_order' => $index,
                ]);

                if ($row->isDirty() && ! $row->save()) {
                    throw new RuntimeException('Location save was vetoed.');
                }

                if ($selection->spaceId !== null && array_key_exists($selection->spaceId, $snapshots) && $row->space_name_snapshot !== $snapshots[$selection->spaceId]) {
                    if (! $row->updateQuietly(['space_name_snapshot' => $snapshots[$selection->spaceId]])) {
                        throw new RuntimeException('Location snapshot save was vetoed.');
                    }
                }

                $retained[] = $row->id;
            }

            foreach ($rows as $row) {
                if (! in_array($row->id, $retained, true) && ! $row->delete()) {
                    throw new RuntimeException('Location deletion was vetoed.');
                }
            }
        });
    }
}
