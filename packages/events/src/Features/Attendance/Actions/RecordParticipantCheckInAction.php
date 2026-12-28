<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Attendance\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Contracts\EventCheckInService;
use AIArmada\Events\Data\AttendanceRecord;
use AIArmada\Events\Events\EventAttendanceCheckedIn;
use AIArmada\Events\Events\RegistrationCheckedIn;
use AIArmada\Events\Features\Attendance\Api\ParticipantAttendanceData;
use AIArmada\Events\Features\Attendance\Api\ParticipantAttendanceStatus;
use AIArmada\Events\Features\Attendance\Api\ParticipantCheckInResult;
use AIArmada\Events\Features\Attendance\Models\EventAttendance;
use AIArmada\Events\Features\Catalog\Api\CatalogApi;
use AIArmada\Events\Features\Registrations\Api\ParticipantAttendancePass;
use AIArmada\Events\Platform\EventWriteGuard;
use AIArmada\Events\Platform\LifecyclePolicy;
use AIArmada\Events\Platform\ModelResolver;
use AIArmada\Ticketing\Features\Passes\Models\Pass;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use LogicException;

final readonly class RecordParticipantCheckInAction
{
    public function __construct(
        private CatalogApi $catalog,
        private ParticipantAttendancePass $passes,
        private UpdateParticipantAttendanceAction $attendance,
        private EventCheckInService $checkIns,
        private LifecyclePolicy $lifecycle,
    ) {}

    public function handle(ParticipantAttendanceData $data): ParticipantCheckInResult
    {
        $eventClass = ModelResolver::eventClass();
        $participantClass = ModelResolver::registrationParticipantClass();
        $registrationClass = ModelResolver::registrationClass();
        $attendanceClass = ModelResolver::attendanceClass();
        $connection = (new $eventClass)->getConnection();

        foreach ([$participantClass, $registrationClass, $attendanceClass, ModelResolver::occurrenceClass(), ModelResolver::sessionClass(), Pass::class] as $class) {
            if ((new $class)->getConnection() !== $connection) {
                throw new LogicException('Participant check-in requires a shared database connection.');
            }
        }

        return $connection->transaction(function () use ($connection, $data, $participantClass, $registrationClass, $attendanceClass): ParticipantCheckInResult {
            EventWriteGuard::findOrFail($data->eventId, lockForUpdate: true);
            $occurrenceId = $data->occurrenceId;

            if ($data->sessionId !== null) {
                $scope = $this->catalog->resolveScope('session', $data->sessionId);

                if ($scope === null || $scope->eventId !== $data->eventId || $scope->occurrenceId === null || ($occurrenceId !== null && $occurrenceId !== $scope->occurrenceId)) {
                    throw new InvalidArgumentException('The selected session does not belong to this event occurrence.');
                }

                $occurrenceId = $scope->occurrenceId;
            }

            if ($occurrenceId !== null && ! $this->catalog->occurrenceBelongsToEvent($occurrenceId, $data->eventId)) {
                throw new InvalidArgumentException('The selected occurrence does not belong to this event.');
            }

            $participant = $participantClass::query()->whereKey($data->participantId)->where('event_id', $data->eventId)->firstOrFail();
            $passId = $this->passes->resolve($data->participantId, $occurrenceId, $data->sessionId);

            if ($passId !== null) {
                $pass = Pass::query()->whereKey($passId)->lockForUpdate()->firstOrFail();

                if (! $pass->isValid()) {
                    throw new InvalidArgumentException('The selected pass is not valid for check-in.');
                }
            }

            $participant = $participant->newQuery()->whereKey($data->participantId)->where('event_id', $data->eventId)->lockForUpdate()->firstOrFail();

            if ($this->passes->resolve($data->participantId, $occurrenceId, $data->sessionId) !== $passId) {
                throw new InvalidArgumentException('The participant pass changed during check-in.');
            }

            $registration = $registrationClass::query()->whereKey($participant->getAttribute('event_registration_id'))->where('event_id', $data->eventId)->lockForUpdate()->firstOrFail();
            $registrationId = (string) $registration->getKey();
            $status = $registration->getAttribute('status');
            $statusValue = is_object($status) && method_exists($status, 'getValue') ? (string) $status->getValue() : (string) $status;

            if (! $this->lifecycle->canCheckInRegistration($statusValue)) {
                throw new InvalidArgumentException('The registration is not eligible for check-in.');
            }

            $existing = $attendanceClass::query()
                ->where('event_id', $data->eventId)
                ->where('event_registration_participant_id', $data->participantId)
                ->where('event_registration_id', $registrationId)
                ->where('event_occurrence_id', $occurrenceId)
                ->where('event_session_id', $data->sessionId)
                ->whereNull('cancelled_at')
                ->latest('created_at')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if ($existing !== null && ! $existing instanceof EventAttendance) {
                throw new LogicException('The configured attendance model must extend EventAttendance.');
            }

            if ($occurrenceId === null) {
                if ($existing !== null
                    && $existing->attendance_type !== ParticipantAttendanceStatus::DidNotAttend->value
                    && ($existing->attendance_type === ParticipantAttendanceStatus::Attended->value || $existing->checked_in_at !== null)
                ) {
                    return new ParticipantCheckInResult((string) $existing->getKey(), $registrationId, false);
                }

                $result = $this->attendance->handle(new ParticipantAttendanceData(
                    eventId: $data->eventId,
                    participantId: $data->participantId,
                    actorId: $data->actorId,
                    actorType: $data->actorType,
                    occurrenceId: null,
                    sessionId: $data->sessionId,
                    note: $existing->notes ?? $data->note,
                    source: $data->source,
                ), ParticipantAttendanceStatus::Attended);

                $owner = OwnerContext::resolve();
                $attendance = $attendanceClass::query()->findOrFail($result->attendanceId);
                $record = $this->record($attendance);

                $connection->afterCommit(static function () use ($owner, $record): void {
                    OwnerContext::withOwner($owner, static function () use ($record): void {
                        event(new EventAttendanceCheckedIn($record));

                        if ($record->registrationId !== null) {
                            event(new RegistrationCheckedIn($record));
                        }
                    });
                });

                return new ParticipantCheckInResult($result->attendanceId, $registrationId, true);
            }

            $result = $this->checkIns->checkInWithResult([
                'event_id' => $data->eventId,
                'event_occurrence_id' => $occurrenceId,
                'event_session_id' => $data->sessionId,
                'event_registration_id' => $registrationId,
                'event_registration_participant_id' => $data->participantId,
                'pass_id' => $passId,
                'attendance_type' => ParticipantAttendanceStatus::Attended->value,
                'check_in_source' => $data->source,
                'verified_by_user_id' => $data->actorId,
                'performed_by_type' => $data->actorType,
                'performed_by_id' => $data->actorId,
                'metadata' => ['staff_assisted' => true],
            ]);

            return new ParticipantCheckInResult($result->attendance->id, $registrationId, $result->created);
        });
    }

    private function record(Model $attendance): AttendanceRecord
    {
        return new AttendanceRecord(
            id: (string) $attendance->getKey(),
            eventId: (string) $attendance->getAttribute('event_id'),
            occurrenceId: $this->nullableString($attendance->getAttribute('event_occurrence_id')),
            sessionId: $this->nullableString($attendance->getAttribute('event_session_id')),
            registrationId: $this->nullableString($attendance->getAttribute('event_registration_id')),
            participantId: $this->nullableString($attendance->getAttribute('event_registration_participant_id')),
            attendanceType: (string) ($attendance->getAttribute('attendance_type') ?? 'registered'),
            checkInSource: $this->nullableString($attendance->getAttribute('check_in_source')),
            checkedInAt: $this->toImmutable($attendance->getAttribute('checked_in_at')),
            checkedOutAt: $this->toImmutable($attendance->getAttribute('checked_out_at')),
            cancelledAt: $this->toImmutable($attendance->getAttribute('cancelled_at')),
            verifiedByUserId: $this->nullableString($attendance->getAttribute('verified_by_user_id')),
        );
    }

    private function nullableString(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (string) $value;
    }

    private function toImmutable(mixed $value): ?CarbonImmutable
    {
        if ($value instanceof CarbonImmutable) {
            return $value;
        }

        if ($value instanceof CarbonInterface || $value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value);
        }

        return null;
    }
}
