<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Attendance\Actions;

use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\Events\Contracts\EventCheckInService;
use AIArmada\Events\Features\Attendance\Api\ParticipantAttendanceData;
use AIArmada\Events\Features\Attendance\Api\ParticipantAttendanceStatus;
use AIArmada\Events\Features\Attendance\Api\ParticipantCheckInResult;
use AIArmada\Events\Features\Attendance\Models\EventAttendance;
use AIArmada\Events\Features\Catalog\Api\CatalogApi;
use AIArmada\Events\Features\Registrations\Api\ParticipantAttendancePass;
use AIArmada\Events\Platform\EventWriteGuard;
use AIArmada\Events\Platform\LifecyclePolicy;
use AIArmada\Events\Platform\ModelResolver;
use AIArmada\Ticketing\Features\Passes\Api\PassesApi;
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
        private PassesApi $passesApi,
    ) {}

    public function handle(ParticipantAttendanceData $data): ParticipantCheckInResult
    {
        $eventClass = ModelResolver::eventClass();
        $participantClass = ModelResolver::registrationParticipantClass();
        $registrationClass = ModelResolver::registrationClass();
        $attendanceClass = ModelResolver::attendanceClass();
        $connection = (new $eventClass)->getConnection();

        foreach ([$participantClass, $registrationClass, $attendanceClass, ModelResolver::occurrenceClass(), ModelResolver::sessionClass(), ModelClassGuard::assertModelClass($this->passesApi->passModelClass())] as $class) {
            if ((new $class)->getConnection() !== $connection) {
                throw new LogicException('Participant check-in requires a shared database connection.');
            }
        }

        return $connection->transaction(function () use ($data, $participantClass, $registrationClass, $attendanceClass): ParticipantCheckInResult {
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
                $passClass = ModelClassGuard::assertModelClass($this->passesApi->passModelClass());
                $pass = $passClass::query()->whereKey($passId)->lockForUpdate()->firstOrFail();

                if (! $this->passesApi->isPassValid((string) $pass->getKey())) {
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

            if ($occurrenceId === null || $existing?->attendance_type === ParticipantAttendanceStatus::DidNotAttend->value) {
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
                    occurrenceId: $occurrenceId,
                    sessionId: $data->sessionId,
                    note: $existing->notes ?? $data->note,
                    source: $data->source,
                ), ParticipantAttendanceStatus::Attended);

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
}
