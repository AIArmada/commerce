<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Attendance\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Contracts\EventCheckInService;
use AIArmada\Events\Data\AttendanceRecord;
use AIArmada\Events\Data\EventCheckInResult;
use AIArmada\Events\Events\EventAttendanceCheckedIn;
use AIArmada\Events\Events\EventAttendanceCheckedOut;
use AIArmada\Events\Events\RegistrationCheckedIn;
use AIArmada\Events\Features\Attendance\Models\EventAttendanceLog;
use AIArmada\Events\Features\Registrations\Api\EventRegistrationParticipantData;
use AIArmada\Events\Features\Registrations\Api\RegistrationsApi;
use AIArmada\Events\Features\Registrations\Api\RegistrationSummary;
use AIArmada\Events\Platform\EventWriteGuard;
use AIArmada\Events\Platform\LifecyclePolicy;
use AIArmada\Events\Platform\ModelResolver;
use AIArmada\Ticketing\Features\Passes\Models\Pass;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeInterface;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

final class DefaultEventCheckInService implements EventCheckInService
{
    public function __construct(
        private readonly RegistrationsApi $registrations,
        private readonly LifecyclePolicy $lifecycle,
    ) {}

    public function checkIn(array $data): AttendanceRecord
    {
        return $this->checkInWithResult($data)->attendance;
    }

    public function checkInWithResult(array $data): EventCheckInResult
    {
        if (($data['event_id'] ?? null) === null || $data['event_id'] === '') {
            throw new InvalidArgumentException('An event_id is required for check-in.');
        }

        $eventId = (string) $data['event_id'];
        EventWriteGuard::findOrFail($eventId);
        $this->validateCheckInData($data);

        $registration = $this->resolveRegistration($eventId, $data['event_registration_id'] ?? null);
        $participant = $this->resolveParticipant($eventId, $data['event_registration_participant_id'] ?? null, $registration);

        if ($registration === null && $participant !== null) {
            $registration = $this->registrations->summarize($participant->registrationId);

            if ($registration === null || $registration->eventId !== $eventId) {
                throw new InvalidArgumentException('The selected participant does not belong to the selected event.');
            }
        }

        if ($registration !== null && ! $this->lifecycle->canCheckInRegistration($registration->status)) {
            throw new InvalidArgumentException(sprintf(
                'Registration status [%s] is not eligible for check-in.',
                $registration->status,
            ));
        }

        $pass = $this->resolvePass($eventId, $data['pass_id'] ?? null, $registration);
        $registrationType = $this->registrations->registrationMorphClass();

        if ($registration === null
            && $pass !== null
            && $pass->registration_type === $registrationType
            && $pass->registration_id !== null) {
            $registration = $this->registrations->summarize((string) $pass->registration_id);

            if ($registration === null || $registration->eventId !== $eventId) {
                throw new InvalidArgumentException('The selected pass does not belong to the selected event.');
            }

            if (! $this->lifecycle->canCheckInRegistration($registration->status)) {
                throw new InvalidArgumentException(sprintf(
                    'Registration status [%s] is not eligible for check-in.',
                    $registration->status,
                ));
            }
        }

        if ($pass !== null && ! $pass->isValid()) {
            throw new InvalidArgumentException('The selected pass is not valid for check-in.');
        }

        $passScope = $this->passScopeIds($pass);
        $passSessionId = $passScope['sessionId'];
        $passOccurrenceId = $passScope['occurrenceId'];

        $session = $this->resolveSession(
            $eventId,
            $data['event_session_id'] ?? $passSessionId ?? $registration->sessionId ?? $participant?->sessionId,
        );

        if ($passSessionId !== null && (string) $session?->getKey() !== (string) $passSessionId) {
            throw new InvalidArgumentException('The selected pass does not belong to the selected event session.');
        }

        $occurrenceId = $data['event_occurrence_id']
            ?? $session?->getAttribute('event_occurrence_id')
            ?? $registration->occurrenceId
            ?? $passOccurrenceId
            ?? $participant->occurrenceId
            ?? null;

        $occurrenceId = $occurrenceId !== null ? (string) $occurrenceId : null;
        $isWalkIn = ($data['attendance_type'] ?? null) === 'walk_in';
        $occurrenceId = $this->resolveOccurrenceId($eventId, $occurrenceId, $isWalkIn);

        if ($session !== null && (string) $session->getAttribute('event_occurrence_id') !== $occurrenceId) {
            throw new InvalidArgumentException('The selected session does not belong to the selected event occurrence.');
        }

        if ($registration?->occurrenceId !== null && $registration->occurrenceId !== $occurrenceId) {
            throw new InvalidArgumentException('The selected registration does not belong to the selected event occurrence.');
        }

        if ($passOccurrenceId !== null && (string) $passOccurrenceId !== $occurrenceId) {
            throw new InvalidArgumentException('The selected pass does not belong to the selected event occurrence.');
        }

        if ($pass !== null
            && $registration !== null
            && ($pass->registration_type !== $registrationType
                || (string) $pass->registration_id !== $registration->id)) {
            throw new InvalidArgumentException('The selected pass does not belong to the selected registration.');
        }

        $eventClass = ModelResolver::eventClass();
        $connection = (new $eventClass)->getConnection();

        foreach ([ModelResolver::occurrenceClass(), ModelResolver::sessionClass(), ModelResolver::registrationClass(), ModelResolver::registrationParticipantClass(), ModelResolver::attendanceClass(), EventAttendanceLog::class, Pass::class] as $class) {
            if ((new $class)->getConnection() !== $connection) {
                throw new LogicException('Check-in requires a shared database connection.');
            }
        }

        if (isset($data['attendee_type']) && (new ($this->resolveModelClass($data['attendee_type'], 'attendee_type')))->getConnection() !== $connection) {
            throw new LogicException('The attendee must share the event database connection.');
        }

        [$attendance, $wasCreated] = $connection->transaction(function () use (
            $data,
            $eventId,
            $isWalkIn,
            $occurrenceId,
            $participant,
            $pass,
            $registration,
            $session,
        ): array {
            EventWriteGuard::findOrFail($eventId, lockForUpdate: true);
            $sessionId = $session !== null ? (string) $session->getKey() : null;

            [$lockedPass, $lockedParticipant, $lockedRegistration] = $this->lockCheckInIdentity(
                $pass,
                $participant,
                $registration,
                $eventId,
                $occurrenceId,
                $sessionId,
                $data['attendee_type'] ?? null,
                $data['attendee_id'] ?? null,
            );

            if ($lockedRegistration !== null && ((string) $lockedRegistration->getAttribute('event_id') !== $eventId
                || ! $this->lifecycle->canCheckInRegistration($this->statusValue($lockedRegistration)))) {
                throw new InvalidArgumentException('The selected registration is no longer eligible for check-in.');
            }

            if ($lockedParticipant !== null && ((string) $lockedParticipant->getAttribute('event_id') !== $eventId
                || (string) $lockedParticipant->getAttribute('event_registration_id') !== (string) $lockedRegistration?->getKey())) {
                throw new InvalidArgumentException('The selected participant no longer belongs to the selected registration.');
            }

            if ($lockedPass !== null && $lockedRegistration !== null && (
                $lockedPass->registration_type !== $this->registrations->registrationMorphClass()
                || (string) $lockedPass->registration_id !== (string) $lockedRegistration->getKey()
            )) {
                throw new InvalidArgumentException('The selected pass no longer belongs to the selected registration.');
            }

            $this->revalidateLockedScope(
                $lockedPass,
                $lockedParticipant,
                $lockedRegistration,
                $eventId,
                $occurrenceId,
                $sessionId,
                $isWalkIn,
            );

            $existing = $this->findActiveAttendance(
                eventId: $eventId,
                occurrenceId: $occurrenceId,
                sessionId: $session !== null ? (string) $session->getKey() : null,
                registrationId: $registration?->id,
                participantId: $participant?->id,
                passId: $pass !== null ? (string) $pass->getKey() : null,
                attendeeType: $data['attendee_type'] ?? null,
                attendeeId: $data['attendee_id'] ?? null,
            );

            if ($existing !== null && ! $this->isDidNotAttend($existing)) {
                return [$existing, false];
            }

            if ($existing !== null) {
                $metadata = $existing->getAttribute('metadata');
                $metadata = is_array($metadata) ? $metadata : [];
                $incomingMetadata = $data['metadata'] ?? null;

                if (is_array($incomingMetadata)) {
                    $metadata = array_replace_recursive($metadata, $incomingMetadata);
                }

                if (! $existing->update([
                    'attendance_type' => $data['attendance_type'] ?? 'registered',
                    'checked_in_at' => CarbonImmutable::now(),
                    'checked_out_at' => null,
                    'check_in_source' => $data['check_in_source'] ?? 'manual',
                    'verified_by_user_id' => $data['verified_by_user_id'] ?? null,
                    'notes' => $data['notes'] ?? $existing->getAttribute('notes'),
                    'metadata' => $metadata === [] ? null : $metadata,
                ])) {
                    throw new RuntimeException('Check-in persistence was cancelled.');
                }

                $log = EventAttendanceLog::query()->create([
                    'event_attendance_id' => $existing->getKey(),
                    'action' => 'checked_in',
                    'source' => $data['check_in_source'] ?? 'manual',
                    'performed_by_type' => $data['performed_by_type'] ?? null,
                    'performed_by_id' => $data['performed_by_id'] ?? null,
                    'occurred_at' => CarbonImmutable::now(),
                ]);

                if (! $log->exists) {
                    throw new RuntimeException('Check-in log persistence was cancelled.');
                }

                return [$existing->refresh(), true];
            }

            $attendanceClass = ModelResolver::attendanceClass();

            /** @var Model $attendance */
            $attendance = $attendanceClass::query()->create([
                'event_id' => $eventId,
                'event_occurrence_id' => $occurrenceId,
                'event_session_id' => $session !== null ? (string) $session->getKey() : null,
                'event_registration_id' => $registration?->id,
                'event_registration_participant_id' => $participant?->id,
                'pass_id' => $pass !== null ? (string) $pass->getKey() : null,
                'attendee_type' => $data['attendee_type'] ?? null,
                'attendee_id' => $data['attendee_id'] ?? null,
                'attendance_type' => $data['attendance_type'] ?? 'registered',
                'checked_in_at' => CarbonImmutable::now(),
                'check_in_source' => $data['check_in_source'] ?? 'manual',
                'verified_by_user_id' => $data['verified_by_user_id'] ?? null,
                'notes' => $data['notes'] ?? null,
                'metadata' => $data['metadata'] ?? null,
            ]);

            if (! $attendance->exists) {
                throw new RuntimeException('Check-in persistence was cancelled.');
            }

            $log = EventAttendanceLog::query()->create([
                'event_attendance_id' => $attendance->getKey(),
                'action' => 'checked_in',
                'source' => $data['check_in_source'] ?? 'manual',
                'performed_by_type' => $data['performed_by_type'] ?? null,
                'performed_by_id' => $data['performed_by_id'] ?? null,
                'occurred_at' => CarbonImmutable::now(),
            ]);

            if (! $log->exists) {
                throw new RuntimeException('Check-in log persistence was cancelled.');
            }

            return [$attendance, true];
        });

        $record = $this->record($attendance);

        if ($wasCreated) {
            $owner = OwnerContext::resolve();

            $connection->afterCommit(static function () use ($owner, $record): void {
                OwnerContext::withOwner($owner, static function () use ($record): void {
                    event(new EventAttendanceCheckedIn($record));

                    if ($record->registrationId !== null) {
                        event(new RegistrationCheckedIn($record));
                    }
                });
            });
        }

        return new EventCheckInResult($record, $wasCreated);
    }

    public function checkOut(string $attendanceId, mixed $actor = null): void
    {
        $connection = $this->attendanceConnection();

        $attendance = $connection->transaction(function () use ($attendanceId, $actor): ?Model {
            $attendance = $this->lockAttendanceForMutation($attendanceId);

            if ($attendance->getAttribute('checked_out_at') !== null) {
                return null;
            }

            if ($attendance->getAttribute('cancelled_at') !== null || $attendance->getAttribute('checked_in_at') === null) {
                throw new InvalidArgumentException('Only an active check-in can be checked out.');
            }

            $now = CarbonImmutable::now();

            if (! $attendance->update(['checked_out_at' => $now])) {
                throw new RuntimeException('Check-out persistence was cancelled.');
            }

            $log = EventAttendanceLog::query()->create([
                'event_attendance_id' => $attendance->getKey(),
                'action' => 'checked_out',
                'source' => $attendance->getAttribute('check_in_source') ?? 'manual',
                'performed_by_type' => $actor instanceof Model ? $actor->getMorphClass() : null,
                'performed_by_id' => $actor instanceof Model ? $actor->getKey() : null,
                'occurred_at' => $now,
            ]);

            if (! $log->exists) {
                throw new RuntimeException('Check-out log persistence was cancelled.');
            }

            return $attendance;
        });

        if ($attendance !== null) {
            $owner = OwnerContext::resolve();
            $record = $this->record($attendance);

            $connection->afterCommit(static function () use ($owner, $record): void {
                OwnerContext::withOwner($owner, static function () use ($record): void {
                    event(new EventAttendanceCheckedOut($record));
                });
            });
        }
    }

    public function cancelCheckIn(string $attendanceId, string $reason, mixed $actor = null): void
    {
        $this->attendanceConnection()->transaction(function () use ($attendanceId, $reason, $actor): void {
            $attendance = $this->lockAttendanceForMutation($attendanceId);

            if ($attendance->getAttribute('cancelled_at') !== null) {
                return;
            }

            if ($attendance->getAttribute('checked_in_at') === null) {
                throw new InvalidArgumentException('Only a recorded check-in can be cancelled.');
            }

            $now = CarbonImmutable::now();

            if (! $attendance->update([
                'cancelled_at' => $now,
            ])) {
                throw new RuntimeException('Check-in cancellation persistence was cancelled.');
            }

            $log = EventAttendanceLog::query()->create([
                'event_attendance_id' => $attendance->getKey(),
                'action' => 'cancelled_check_in',
                'source' => $attendance->getAttribute('check_in_source') ?? 'manual',
                'performed_by_type' => $actor instanceof Model ? $actor->getMorphClass() : null,
                'performed_by_id' => $actor instanceof Model ? $actor->getKey() : null,
                'occurred_at' => $now,
                'notes' => $reason,
            ]);

            if (! $log->exists) {
                throw new RuntimeException('Check-in cancellation log persistence was cancelled.');
            }
        });
    }

    private function attendanceConnection(): Connection
    {
        $eventClass = ModelResolver::eventClass();
        $attendanceClass = ModelResolver::attendanceClass();
        $connection = (new $eventClass)->getConnection();

        if ((new $attendanceClass)->getConnection() !== $connection || (new EventAttendanceLog)->getConnection() !== $connection) {
            throw new LogicException('Attendance mutations require a shared database connection.');
        }

        return $connection;
    }

    private function lockAttendanceForMutation(string $attendanceId): Model
    {
        $attendanceClass = ModelResolver::attendanceClass();
        $attendance = $attendanceClass::query()->whereKey($attendanceId)->firstOrFail();
        $eventId = (string) $attendance->getAttribute('event_id');

        EventWriteGuard::findOrFail($eventId, lockForUpdate: true);

        return $attendanceClass::query()
            ->whereKey($attendanceId)
            ->where('event_id', $eventId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function validateCheckInData(array $data): void
    {
        $attendeeType = $data['attendee_type'] ?? null;
        $attendeeId = $data['attendee_id'] ?? null;

        if ($attendeeType === null xor $attendeeId === null) {
            throw new InvalidArgumentException('The attendee type and id must both be present or both be null.');
        }

        if ($attendeeType !== null) {
            $attendeeClass = $this->resolveModelClass($attendeeType, 'attendee_type');

            if (! is_string($attendeeId) || $attendeeId === '') {
                throw new InvalidArgumentException('The attendee id must be a non-empty string.');
            }

            if (! $attendeeClass::query()->whereKey($attendeeId)->exists()) {
                throw new InvalidArgumentException('The selected attendee does not exist.');
            }
        }

        $this->assertNullOrNonEmptyString($data['attendance_type'] ?? null, 'attendance_type', 64);
        $this->assertNullOrNonEmptyString($data['check_in_source'] ?? null, 'check_in_source', 64);

        $verifiedBy = $data['verified_by_user_id'] ?? null;

        if ($verifiedBy !== null && (! is_string($verifiedBy) || ! Str::isUuid($verifiedBy))) {
            throw new InvalidArgumentException('The verified_by_user_id must be a valid UUID.');
        }

        if (array_key_exists('notes', $data) && $data['notes'] !== null) {
            if (! is_string($data['notes'])) {
                throw new InvalidArgumentException('Check-in notes must be a string.');
            }

            if (mb_strlen($data['notes']) > 5000) {
                throw new InvalidArgumentException('Check-in notes may not exceed 5000 characters.');
            }
        }

        if (array_key_exists('metadata', $data) && $data['metadata'] !== null && ! is_array($data['metadata'])) {
            throw new InvalidArgumentException('Check-in metadata must be an array.');
        }

        $performerType = $data['performed_by_type'] ?? null;
        $performerId = $data['performed_by_id'] ?? null;

        if ($performerType === null xor $performerId === null) {
            throw new InvalidArgumentException('The performed_by type and id must both be present or both be null.');
        }

        if ($performerType !== null && (! is_string($performerType) || mb_trim($performerType) === '' || mb_strlen($performerType) > 255)) {
            throw new InvalidArgumentException('The performed_by type must be a non-empty string.');
        }

        if ($performerType !== null) {
            if (! is_string($performerId) && ! is_int($performerId)) {
                throw new InvalidArgumentException('The performed_by id must be a string or integer.');
            }

            if ((string) $performerId === '') {
                throw new InvalidArgumentException('The performed_by id must not be empty.');
            }
        }
    }

    /**
     * @return class-string<Model>
     */
    private function resolveModelClass(mixed $type, string $field): string
    {
        if (! is_string($type) || $type === '') {
            throw new InvalidArgumentException(sprintf('The %s must be a model class name.', $field));
        }

        $class = Relation::getMorphedModel($type) ?? $type;

        if (! is_a($class, Model::class, true)) {
            throw new InvalidArgumentException(sprintf('The %s must reference an Eloquent model.', $field));
        }

        return $class;
    }

    private function assertNullOrNonEmptyString(mixed $value, string $field, int $maxLength): void
    {
        if ($value === null) {
            return;
        }

        if (! is_string($value) || mb_trim($value) === '') {
            throw new InvalidArgumentException(sprintf('The %s must be a non-empty string.', $field));
        }

        if (mb_strlen($value) > $maxLength) {
            throw new InvalidArgumentException(sprintf('The %s may not exceed %d characters.', $field, $maxLength));
        }
    }

    /**
     * @return array{0: ?Pass, 1: ?Model, 2: ?Model}
     */
    private function lockCheckInIdentity(
        ?Pass $pass,
        ?EventRegistrationParticipantData $participant,
        ?RegistrationSummary $registration,
        string $eventId,
        string $occurrenceId,
        ?string $sessionId,
        mixed $attendeeType = null,
        mixed $attendeeId = null,
    ): array {
        $lockedPass = null;
        $lockedParticipant = null;
        $lockedRegistration = null;

        if ($pass !== null) {
            $lockedPass = Pass::query()
                ->with(['ticketable', 'registration'])
                ->whereKey($pass->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (! $lockedPass->isValid()) {
                throw new InvalidArgumentException('The selected pass is no longer valid for check-in.');
            }

            if (! $this->passBelongsToEvent($lockedPass, $eventId)) {
                throw new InvalidArgumentException('The selected pass does not belong to the selected event.');
            }

            $passScope = $this->passScopeIds($lockedPass);

            if ($passScope['occurrenceId'] !== null && (string) $passScope['occurrenceId'] !== $occurrenceId) {
                throw new InvalidArgumentException('The selected pass no longer belongs to the selected event occurrence.');
            }

            if ($passScope['sessionId'] !== null && (string) $passScope['sessionId'] !== $sessionId) {
                throw new InvalidArgumentException('The selected pass no longer belongs to the selected event session.');
            }
        }

        if ($participant !== null) {
            $participantClass = ModelResolver::registrationParticipantClass();
            $lockedParticipant = $participantClass::query()->whereKey($participant->id)->lockForUpdate()->firstOrFail();
        }

        if ($registration !== null) {
            $registrationClass = ModelResolver::registrationClass();
            $lockedRegistration = $registrationClass::query()->whereKey($registration->id)->lockForUpdate()->firstOrFail();
        }

        if (is_string($attendeeType) && $attendeeType !== '' && $attendeeId !== null) {
            $attendeeClass = $this->resolveModelClass($attendeeType, 'attendee_type');
            $attendeeClass::query()->whereKey($attendeeId)->lockForUpdate()->firstOrFail();
        }

        return [$lockedPass, $lockedParticipant, $lockedRegistration];
    }

    private function revalidateLockedScope(
        ?Pass $lockedPass,
        ?Model $lockedParticipant,
        ?Model $lockedRegistration,
        string $eventId,
        string $occurrenceId,
        ?string $sessionId,
        bool $isWalkIn,
    ): void {
        if ($lockedPass instanceof Pass) {
            $passScope = $this->passScopeIds($lockedPass);

            if ($passScope['occurrenceId'] !== null && (string) $passScope['occurrenceId'] !== $occurrenceId) {
                throw new InvalidArgumentException('The selected pass no longer belongs to the selected event occurrence.');
            }

            if ($passScope['sessionId'] !== null && (string) $passScope['sessionId'] !== $sessionId) {
                throw new InvalidArgumentException('The selected pass no longer belongs to the selected event session.');
            }
        }

        $this->assertLockedScope($lockedParticipant, 'event_occurrence_id', $occurrenceId, 'The selected participant no longer belongs to the selected event occurrence.');
        $this->assertLockedScope($lockedParticipant, 'event_session_id', $sessionId, 'The selected participant no longer belongs to the selected event session.');
        $this->assertLockedScope($lockedRegistration, 'event_occurrence_id', $occurrenceId, 'The selected registration no longer belongs to the selected event occurrence.');
        $this->assertLockedScope($lockedRegistration, 'event_session_id', $sessionId, 'The selected registration no longer belongs to the selected event session.');

        $sessionClass = ModelResolver::sessionClass();
        $occurrenceClass = ModelResolver::occurrenceClass();

        if ($sessionId !== null) {
            $session = $sessionClass::query()
                ->whereKey($sessionId)
                ->where('event_id', $eventId)
                ->lockForUpdate()
                ->first();

            if (! $session instanceof Model) {
                throw new InvalidArgumentException('The selected session does not belong to the selected event.');
            }

            $this->assertLockedScope($session, 'event_occurrence_id', $occurrenceId, 'The selected session no longer belongs to the selected event occurrence.');
        }

        $occurrence = $occurrenceClass::query()
            ->whereKey($occurrenceId)
            ->where('event_id', $eventId)
            ->lockForUpdate()
            ->first();

        if (! $occurrence instanceof Model) {
            throw new InvalidArgumentException('The selected occurrence does not belong to the selected event.');
        }

        $this->assertOccurrenceAcceptsCheckIn($occurrence, $isWalkIn);
    }

    /**
     * @return array{sessionId: ?string, occurrenceId: ?string}
     */
    private function passScopeIds(?Pass $pass): array
    {
        if (! $pass instanceof Pass) {
            return ['sessionId' => null, 'occurrenceId' => null];
        }

        $sessionClass = ModelResolver::sessionClass();
        $occurrenceClass = ModelResolver::occurrenceClass();
        $sessionId = $pass->session_id;
        $occurrenceId = $pass->occurrence_id;
        $ticketable = $pass->ticketable;

        if ($sessionId === null && $ticketable instanceof $sessionClass) {
            $sessionId = (string) $ticketable->getKey();
        }

        if ($occurrenceId === null && $ticketable instanceof $occurrenceClass) {
            $occurrenceId = (string) $ticketable->getKey();
        }

        return [
            'sessionId' => $sessionId !== null ? (string) $sessionId : null,
            'occurrenceId' => $occurrenceId !== null ? (string) $occurrenceId : null,
        ];
    }

    private function assertLockedScope(?Model $model, string $column, ?string $expectedId, string $message): void
    {
        if (! $model instanceof Model) {
            return;
        }

        $actualId = $model->getAttribute($column);

        if ($actualId !== null && (string) $actualId !== (string) $expectedId) {
            throw new InvalidArgumentException($message);
        }
    }

    private function isDidNotAttend(Model $attendance): bool
    {
        return $attendance->getAttribute('attendance_type') === 'did_not_attend';
    }

    private function findActiveAttendance(
        string $eventId,
        string $occurrenceId,
        ?string $sessionId,
        ?string $registrationId,
        ?string $participantId,
        ?string $passId,
        mixed $attendeeType,
        mixed $attendeeId,
    ): ?Model {
        if ($registrationId === null
            && $participantId === null
            && $passId === null
            && $attendeeType === null
            && $attendeeId === null) {
            return null;
        }

        $attendanceClass = ModelResolver::attendanceClass();

        /** @var Model|null $attendance */
        $attendance = $attendanceClass::query()
            ->where('event_id', $eventId)
            ->where('event_occurrence_id', $occurrenceId)
            ->when($sessionId !== null, fn ($query) => $query->where('event_session_id', $sessionId), fn ($query) => $query->whereNull('event_session_id'))
            ->whereNull('checked_out_at')
            ->whereNull('cancelled_at')
            ->when($passId !== null, fn ($query) => $query->where('pass_id', $passId))
            ->when($passId === null && $participantId !== null, fn ($query) => $query->where('event_registration_participant_id', $participantId))
            ->when($passId === null && $participantId === null && $registrationId !== null, fn ($query) => $query->where('event_registration_id', $registrationId))
            ->when(
                $passId === null && $participantId === null && $registrationId === null && $attendeeType !== null && $attendeeId !== null,
                fn ($query) => $query->where('attendee_type', $attendeeType)->where('attendee_id', $attendeeId),
            )
            ->first();

        return $attendance;
    }

    private function resolveOccurrenceId(string $eventId, ?string $occurrenceId, bool $isWalkIn): string
    {
        $occurrenceClass = ModelResolver::occurrenceClass();

        if ($occurrenceId === null) {
            $statuses = $isWalkIn
                ? config('events.lifecycle.occurrence.walk_in_accepting_statuses', ['scheduled', 'published', 'rescheduled', 'live'])
                : config('events.lifecycle.occurrence.check_in_accepting_statuses', ['scheduled', 'published', 'rescheduled', 'live']);

            /** @var Model|null $occurrence */
            $occurrence = $occurrenceClass::query()
                ->where('event_id', $eventId)
                ->whereIn('status', $statuses)
                ->orderBy('starts_at')
                ->first();

            if ($occurrence === null) {
                throw new InvalidArgumentException('An event occurrence is required for check-in.');
            }

            return (string) $occurrence->getKey();
        }

        /** @var Model|null $occurrence */
        $occurrence = $occurrenceClass::query()
            ->whereKey($occurrenceId)
            ->where('event_id', $eventId)
            ->first();

        if (! $occurrence instanceof Model) {
            throw new InvalidArgumentException('The selected occurrence does not belong to the selected event.');
        }

        $this->assertOccurrenceAcceptsCheckIn($occurrence, $isWalkIn);

        return $occurrenceId;
    }

    private function assertOccurrenceAcceptsCheckIn(Model $occurrence, bool $isWalkIn): void
    {
        $acceptsCheckIn = $isWalkIn
            ? $this->lifecycle->canWalkIn($this->statusValue($occurrence))
            : $this->lifecycle->canCheckIn($this->statusValue($occurrence));

        if (! $acceptsCheckIn) {
            throw new InvalidArgumentException('The selected occurrence is not accepting check-ins.');
        }

    }

    private function statusValue(Model $model): string
    {
        $status = $model->getAttribute('status');

        return is_object($status) && method_exists($status, 'getValue')
            ? (string) $status->getValue()
            : (string) $status;
    }

    private function resolveSession(string $eventId, mixed $sessionId): ?Model
    {
        if ($sessionId === null) {
            return null;
        }

        $sessionClass = ModelResolver::sessionClass();

        /** @var Model|null $session */
        $session = $sessionClass::query()
            ->whereKey($sessionId)
            ->where('event_id', $eventId)
            ->first();

        if ($session === null) {
            throw new InvalidArgumentException('The selected session does not belong to the selected event.');
        }

        return $session;
    }

    private function resolveRegistration(string $eventId, mixed $registrationId): ?RegistrationSummary
    {
        if ($registrationId === null) {
            return null;
        }

        $registration = $this->registrations->summarize((string) $registrationId);

        if ($registration === null || $registration->eventId !== $eventId) {
            throw new InvalidArgumentException('The selected registration does not belong to the selected event.');
        }

        return $registration;
    }

    private function resolveParticipant(
        string $eventId,
        mixed $participantId,
        ?RegistrationSummary $registration,
    ): ?EventRegistrationParticipantData {
        if ($participantId === null) {
            return null;
        }

        $participant = $this->registrations->findParticipant((string) $participantId);

        if ($participant === null || $participant->eventId !== $eventId) {
            throw new InvalidArgumentException('The selected participant does not belong to the selected registration.');
        }

        if ($registration !== null && $participant->registrationId !== $registration->id) {
            throw new InvalidArgumentException('The selected participant does not belong to the selected registration.');
        }

        return $participant;
    }

    private function resolvePass(string $eventId, mixed $passId, ?RegistrationSummary $registration): ?Pass
    {
        if ($passId === null) {
            return null;
        }

        $registrationType = $this->registrations->registrationMorphClass();
        $registrationId = $registration?->id;

        $pass = Pass::query()
            ->whereKey($passId)
            ->with(['ticketable', 'registration', 'holder'])
            ->when(
                $registrationId !== null,
                fn ($query) => $query
                    ->where('registration_type', $registrationType)
                    ->where('registration_id', $registrationId),
            )
            ->first();

        if (! $pass instanceof Pass || ! $this->passBelongsToEvent($pass, $eventId)) {
            throw new InvalidArgumentException('The selected pass does not belong to the selected registration.');
        }

        return $pass;
    }

    private function passBelongsToEvent(Pass $pass, string $eventId): bool
    {
        $sessionClass = ModelResolver::sessionClass();
        $occurrenceClass = ModelResolver::occurrenceClass();
        $eventClass = ModelResolver::eventClass();

        if ($pass->session_id !== null) {
            return $sessionClass::query()
                ->whereKey($pass->session_id)
                ->where('event_id', $eventId)
                ->exists();
        }

        if ($pass->occurrence_id !== null) {
            return $occurrenceClass::query()
                ->whereKey($pass->occurrence_id)
                ->where('event_id', $eventId)
                ->exists();
        }

        $ticketable = $pass->ticketable;

        if ($ticketable instanceof $eventClass) {
            return (string) $ticketable->getKey() === $eventId;
        }

        if ($ticketable instanceof $occurrenceClass || $ticketable instanceof $sessionClass) {
            return (string) $ticketable->getAttribute('event_id') === $eventId;
        }

        $registrationId = $pass->registration_id;

        if ($registrationId === null) {
            return false;
        }

        $registration = $this->registrations->summarize((string) $registrationId);

        return $registration !== null && $registration->eventId === $eventId;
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
