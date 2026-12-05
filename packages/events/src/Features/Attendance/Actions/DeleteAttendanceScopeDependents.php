<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Attendance\Actions;

use AIArmada\Events\Features\Attendance\Api\ParticipantAttendanceDeletion;
use AIArmada\Events\Platform\EventWriteGuard;
use AIArmada\Events\Platform\ModelResolver;
use InvalidArgumentException;
use LogicException;

final class DeleteAttendanceScopeDependents implements ParticipantAttendanceDeletion
{
    public function deleteForScope(string $scopeType, string $scopeId, ?string $morphClass = null): void
    {
        $column = match ($scopeType) {
            'event' => 'event_id',
            'occurrence' => 'event_occurrence_id',
            'session' => 'event_session_id',
            'registration' => 'event_registration_id',
            default => throw new InvalidArgumentException(sprintf('Unknown event scope type [%s].', $scopeType)),
        };

        $class = ModelResolver::attendanceClass();

        (new $class)->getConnection()->transaction(function () use ($class, $column, $scopeId): void {
            foreach ($class::query()->where($column, $scopeId)->lazyById(200) as $attendance) {
                if ($attendance->delete() !== true) {
                    throw new LogicException('Attendance deletion was vetoed.');
                }
            }
        });
    }

    public function deleteForParticipant(string $eventId, string $participantId): void
    {
        $class = ModelResolver::attendanceClass();
        $connection = (new $class)->getConnection();

        $connection->transaction(function () use ($class, $connection, $eventId, $participantId): void {
            $event = EventWriteGuard::findOrFail($eventId, lockForUpdate: true);

            if ($event->getConnection() !== $connection) {
                throw new LogicException('Attendance and event must share a database connection.');
            }

            $query = $class::query()->where('event_registration_participant_id', $participantId);

            if ($query->clone()->withoutGlobalScope(EventWriteGuard::OWNER_SCOPE)->where('event_id', '!=', $eventId)->exists()) {
                throw new LogicException('A participant attendance belongs to a different event.');
            }

            foreach ($query->where('event_id', $eventId)->lazyById(200) as $attendance) {
                if ($attendance->delete() !== true) {
                    throw new LogicException('Participant attendance deletion was vetoed.');
                }
            }
        });
    }
}
