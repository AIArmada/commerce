<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Venues\Actions;

use AIArmada\Events\Features\Venues\Models\EventFacility;
use AIArmada\Events\Features\Venues\Models\EventLocation;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;

final class GuardEventVenueScopeReferenceAction
{
    public function handle(EventLocation | EventFacility $location): void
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
