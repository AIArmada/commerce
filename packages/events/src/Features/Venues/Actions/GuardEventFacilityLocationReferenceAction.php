<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Venues\Actions;

use AIArmada\Events\Features\Venues\Models\EventFacility;
use AIArmada\Events\Features\Venues\Models\EventLocation;
use AIArmada\Events\Platform\EventWriteGuard;
use AIArmada\Events\Platform\ModelResolver;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;

final class GuardEventFacilityLocationReferenceAction
{
    public function handle(EventFacility $facility): void
    {
        $connection = $facility->getConnection();
        $eventClass = ModelResolver::eventClass();

        if ((new $eventClass)->getConnection() !== $connection || (new EventLocation)->getConnection() !== $connection || $connection->transactionLevel() === 0) {
            throw new LogicException('Event facilities require a shared active database transaction.');
        }

        $eventId = $facility->event_id;
        $originalEventId = $facility->exists ? $facility->getRawOriginal('event_id') : $eventId;

        if (! is_string($originalEventId) || $originalEventId !== $eventId || ! Str::isUuid($eventId)) {
            throw new AuthorizationException('Invalid event facility ownership.');
        }

        EventWriteGuard::findOrFail($eventId, lockForUpdate: true);

        if ($facility->exists) {
            $id = $facility->getRawOriginal($facility->getKeyName());

            if (! is_string($id) || $id !== $facility->getKey()) {
                throw new AuthorizationException('Invalid event facility identity.');
            }

            $persisted = $facility->newQuery()->whereKey($id)->firstOrFail();

            if ($persisted->event_id !== $eventId
                || $persisted->event_location_id !== $facility->getRawOriginal('event_location_id')
                || $persisted->event_occurrence_id !== $facility->getRawOriginal('event_occurrence_id')
                || $persisted->event_session_id !== $facility->getRawOriginal('event_session_id')) {
                throw new AuthorizationException('Event facility changed before saving.');
            }
        }

        if (! $facility->exists || $facility->isDirty(['event_occurrence_id', 'event_session_id'])) {
            app(GuardEventVenueScopeReferenceAction::class)->handle($facility);
        }

        $locationId = $facility->event_location_id;

        if ($locationId === null) {
            return;
        }

        if (! Str::isUuid($locationId) || EventLocation::query()->whereKey($locationId)->where('event_id', $eventId)->lockForUpdate()->first(['id']) === null) {
            throw ValidationException::withMessages(['event_location_id' => 'The selected event location is unavailable.']);
        }
    }
}
