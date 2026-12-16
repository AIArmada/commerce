<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Venues\Actions;

use AIArmada\Events\Features\Venues\Models\EventLocation;
use AIArmada\Events\Platform\EventWriteGuard;
use AIArmada\Events\Platform\ModelResolver;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;

final class GuardEventLocationReferenceAction
{
    public function handle(EventLocation $location): void
    {
        $connection = $location->getConnection();
        $eventClass = ModelResolver::eventClass();

        if ((new $eventClass)->getConnection() !== $connection || $connection->transactionLevel() === 0) {
            throw new LogicException('Event location writes require a shared active database transaction.');
        }

        $eventId = $location->event_id;
        $originalEventId = $location->exists ? $location->getRawOriginal('event_id') : $eventId;

        if (! is_string($originalEventId) || $originalEventId !== $eventId || ! Str::isUuid($eventId)) {
            throw new AuthorizationException('Invalid event location ownership.');
        }

        EventWriteGuard::findOrFail($eventId, lockForUpdate: true);

        if (! $location->exists || $location->isDirty(['event_occurrence_id', 'event_session_id'])) {
            $this->validateScope($location);
        }

        if ($location->venue_space_id !== null && (! $location->exists || $location->isDirty('venue_space_id'))) {
            $space = $location->venueSpace();

            if ($space->getRelated()->getConnection() !== $connection) {
                throw new LogicException('Event location and venue space must share an active database transaction.');
            }

            if ($space->lockForUpdate()->first(['id']) === null) {
                throw ValidationException::withMessages(['venue_space_id' => 'The selected space is unavailable.']);
            }
        }

        if (! $location->exists) {
            return;
        }

        $id = $location->getRawOriginal($location->getKeyName());

        if (! is_string($id) || $id !== $location->getKey()) {
            throw new AuthorizationException('Invalid event location identity.');
        }

        $persisted = $location->newQuery()->whereKey($id)->lockForUpdate()->firstOrFail();

        if ($persisted->event_id !== $eventId
            || $persisted->event_occurrence_id !== $location->getRawOriginal('event_occurrence_id')
            || $persisted->event_session_id !== $location->getRawOriginal('event_session_id')) {
            throw new AuthorizationException('Event location scope changed before saving.');
        }
    }

    private function validateScope(EventLocation $location): void
    {
        $connection = $location->getConnection();
        $occurrenceId = $location->event_occurrence_id;
        $sessionId = $location->event_session_id;

        if ($occurrenceId !== null) {
            $occurrence = $location->occurrence();

            if ($occurrence->getRelated()->getConnection() !== $connection) {
                throw new LogicException('Event location and occurrence must share an active database transaction.');
            }

            if (! Str::isUuid($occurrenceId) || ! $occurrence->where('event_id', $location->event_id)->exists()) {
                throw ValidationException::withMessages(['event_occurrence_id' => 'The selected occurrence is unavailable.']);
            }
        }

        if ($sessionId !== null) {
            $session = $location->session();

            if ($session->getRelated()->getConnection() !== $connection) {
                throw new LogicException('Event location and session must share an active database transaction.');
            }

            if (! Str::isUuid($sessionId) || ! $session->where('event_id', $location->event_id)
                ->when($occurrenceId !== null, fn ($query) => $query->where('event_occurrence_id', $occurrenceId))->exists()) {
                throw ValidationException::withMessages(['event_session_id' => 'The selected session is unavailable.']);
            }
        }
    }
}
