<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Attendance\Actions;

use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\Events\Features\Attendance\Api\ParticipantAttendanceData;
use AIArmada\Events\Features\Attendance\Api\ParticipantAttendanceMutation;
use AIArmada\Events\Features\Attendance\Api\ParticipantAttendanceStatus;
use AIArmada\Events\Features\Attendance\Models\EventAttendance;
use AIArmada\Events\Features\Attendance\Models\EventAttendanceLog;
use AIArmada\Events\Features\Catalog\Api\CatalogApi;
use AIArmada\Events\Features\Registrations\Api\ParticipantAttendancePass;
use AIArmada\Events\Platform\EventWriteGuard;
use AIArmada\Events\Platform\ModelResolver;
use AIArmada\Ticketing\Features\Passes\Api\PassesApi;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

final readonly class UpdateParticipantAttendanceAction
{
    public function __construct(
        private CatalogApi $catalog,
        private ParticipantAttendancePass $passes,
        private PassesApi $passesApi,
    ) {}

    public function handle(ParticipantAttendanceData $data, ParticipantAttendanceStatus $status): ParticipantAttendanceMutation
    {
        if ($status === ParticipantAttendanceStatus::NotRecorded) {
            throw new InvalidArgumentException('Not recorded is represented by the absence of an active attendance record.');
        }

        return $this->mutate($data, $status) ?? throw new LogicException('Attendance was not recorded.');
    }

    public function clear(ParticipantAttendanceData $data): ?ParticipantAttendanceMutation
    {
        return $this->mutate($data, ParticipantAttendanceStatus::NotRecorded);
    }

    private function mutate(ParticipantAttendanceData $data, ParticipantAttendanceStatus $status): ?ParticipantAttendanceMutation
    {
        $eventClass = ModelResolver::eventClass();
        $participantClass = ModelResolver::registrationParticipantClass();
        $registrationClass = ModelResolver::registrationClass();
        $attendanceClass = ModelResolver::attendanceClass();
        $connection = (new $eventClass)->getConnection();

        foreach ([$participantClass, $registrationClass, $attendanceClass, ModelResolver::occurrenceClass(), ModelResolver::sessionClass(), EventAttendanceLog::class, ModelClassGuard::assertModelClass($this->passesApi->passModelClass())] as $class) {
            if ((new $class)->getConnection() !== $connection) {
                throw new LogicException('Participant attendance requires a shared database connection.');
            }
        }

        return $connection->transaction(function () use ($data, $status, $participantClass, $registrationClass, $attendanceClass): ?ParticipantAttendanceMutation {
            EventWriteGuard::findOrFail($data->eventId, lockForUpdate: true);
            $occurrenceId = $this->resolveOccurrence($data);
            $participant = $participantClass::query()
                ->whereKey($data->participantId)
                ->where('event_id', $data->eventId)
                ->first();

            if ($participant === null) {
                throw new InvalidArgumentException('The selected participant does not belong to this event.');
            }

            $passId = $status !== ParticipantAttendanceStatus::NotRecorded
                ? $this->passes->resolve($data->participantId, $occurrenceId, $data->sessionId)
                : null;

            if ($passId !== null) {
                $passClass = ModelClassGuard::assertModelClass($this->passesApi->passModelClass());
                $passClass::query()->whereKey($passId)->lockForUpdate()->firstOrFail();
            }

            $participant = $participantClass::query()
                ->whereKey($data->participantId)
                ->where('event_id', $data->eventId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($status !== ParticipantAttendanceStatus::NotRecorded && $this->passes->resolve($data->participantId, $occurrenceId, $data->sessionId) !== $passId) {
                throw new InvalidArgumentException('The participant pass changed during attendance recording.');
            }

            $registration = $registrationClass::query()
                ->whereKey($participant->getAttribute('event_registration_id'))
                ->where('event_id', $data->eventId)
                ->lockForUpdate()
                ->firstOrFail();

            $attendance = $attendanceClass::query()
                ->where('event_id', $data->eventId)
                ->where('event_registration_participant_id', $data->participantId)
                ->whereNull('cancelled_at')
                ->when($occurrenceId === null, fn ($query) => $query->whereNull('event_occurrence_id'), fn ($query) => $query->where('event_occurrence_id', $occurrenceId))
                ->when($data->sessionId === null, fn ($query) => $query->whereNull('event_session_id'), fn ($query) => $query->where('event_session_id', $data->sessionId))
                ->latest('created_at')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if ($attendance !== null && ! $attendance instanceof EventAttendance) {
                throw new LogicException('The configured attendance model must extend EventAttendance.');
            }

            if ($attendance === null && $status === ParticipantAttendanceStatus::NotRecorded) {
                return null;
            }

            if ($attendance !== null && (string) $attendance->event_registration_id !== (string) $registration->getKey()) {
                throw new LogicException('The existing attendance belongs to a different registration.');
            }

            $previous = $attendance !== null ? $this->previousStatus($attendance) : null;
            $now = CarbonImmutable::now();
            $metadata = $attendance->metadata ?? [];

            if ($status === ParticipantAttendanceStatus::NotRecorded) {
                Arr::set($metadata, 'attendance.cleared_at', $now->toIso8601String());
                Arr::set($metadata, 'attendance.cleared_by_id', $data->actorId);
                $decision = ['cancelled_at' => $now, 'corrected_at' => $now];
                $logAction = 'attendance_cleared';
            } else {
                if ($attendance?->checked_in_at !== null) {
                    Arr::set($metadata, 'attendance.original_checked_in_at', $attendance->checked_in_at->toIso8601String());
                }

                Arr::set($metadata, 'attendance.status', $status->value);
                Arr::set($metadata, 'attendance.updated_at', $now->toIso8601String());
                Arr::set($metadata, 'attendance.updated_by_id', $data->actorId);
                $decision = [
                    'attendance_type' => $status->value,
                    'checked_in_at' => $status === ParticipantAttendanceStatus::Attended ? ($attendance->checked_in_at ?? $now) : null,
                ];
                $logAction = 'attendance_updated';
            }

            if ($attendance === null) {
                $attendance = new $attendanceClass;

                if (! $attendance instanceof EventAttendance) {
                    throw new LogicException('The configured attendance model must extend EventAttendance.');
                }

                $attendance->forceFill([
                    'event_id' => $data->eventId,
                    'event_occurrence_id' => $occurrenceId,
                    'event_session_id' => $data->sessionId,
                    'event_registration_id' => (string) $registration->getKey(),
                    'event_registration_participant_id' => $data->participantId,
                    'pass_id' => $passId,
                ]);
            }

            if (! $attendance->forceFill([
                ...$decision,
                'check_in_source' => $data->source,
                'verified_by_user_id' => $data->actorId,
                'notes' => $data->note,
                'metadata' => $metadata,
            ])->save()) {
                throw new RuntimeException('Attendance persistence failed.');
            }

            $log = EventAttendanceLog::query()->create([
                'event_attendance_id' => (string) $attendance->getKey(),
                'action' => $logAction,
                'source' => $data->source,
                'performed_by_type' => $data->actorType,
                'performed_by_id' => $data->actorId,
                'occurred_at' => $now,
                'notes' => $data->note,
                'metadata' => [
                    'event_id' => $data->eventId,
                    'event_occurrence_id' => $occurrenceId,
                    'event_session_id' => $data->sessionId,
                    'previous_status' => $previous?->value,
                    'new_status' => $status->value,
                ],
            ]);

            if (! $log->exists) {
                throw new RuntimeException('Attendance log creation failed.');
            }

            return new ParticipantAttendanceMutation((string) $attendance->getKey(), $previous, $status);
        });
    }

    private function resolveOccurrence(ParticipantAttendanceData $data): ?string
    {
        if ($data->sessionId !== null) {
            $scope = $this->catalog->resolveScope('session', $data->sessionId);

            if ($scope === null || $scope->eventId !== $data->eventId || $scope->occurrenceId === null || ($data->occurrenceId !== null && $data->occurrenceId !== $scope->occurrenceId)) {
                throw new InvalidArgumentException('The selected session does not belong to this event occurrence.');
            }

            return $scope->occurrenceId;
        }

        if ($data->occurrenceId !== null && ! $this->catalog->occurrenceBelongsToEvent($data->occurrenceId, $data->eventId)) {
            throw new InvalidArgumentException('The selected occurrence does not belong to this event.');
        }

        return $data->occurrenceId;
    }

    private function previousStatus(EventAttendance $attendance): ?ParticipantAttendanceStatus
    {
        if ($attendance->attendance_type === ParticipantAttendanceStatus::DidNotAttend->value) {
            return ParticipantAttendanceStatus::DidNotAttend;
        }

        if ($attendance->attendance_type === ParticipantAttendanceStatus::Attended->value || $attendance->checked_in_at !== null) {
            return ParticipantAttendanceStatus::Attended;
        }

        return null;
    }
}
