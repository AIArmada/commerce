<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Contracts\EventCheckInService;
use AIArmada\Events\Events\EventAttendanceCheckedIn;
use AIArmada\Events\Events\EventAttendanceCheckedOut;
use AIArmada\Events\Events\RegistrationCheckedIn;
use AIArmada\Events\Features\Attendance\Models\EventAttendance;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Catalog\Models\EventSession;
use AIArmada\Events\Features\Registrations\Models\EventRegistration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event as EventFacade;
use Illuminate\Support\Str;

it('checks in an attendee', function (): void {
    $event = Event::factory()->create();
    $occurrence = EventOccurrence::factory()->create(['event_id' => $event->id]);

    $attendance = app(EventCheckInService::class)->checkIn([
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
        'attendance_type' => 'walk_in',
        'check_in_source' => 'admin',
    ]);

    $model = EventAttendance::query()->findOrFail($attendance->id);

    expect($attendance->id)->not->toBeNull()
        ->and($attendance->checkedInAt)->not->toBeNull()
        ->and($model->logs()->count())->toBe(1);
});

it('infers the earliest check-in occurrence without a registration or explicit occurrence', function (): void {
    $event = Event::factory()->create();
    $later = EventOccurrence::factory()->create([
        'event_id' => $event->id,
        'starts_at' => now()->addDays(2),
    ]);
    $earlier = EventOccurrence::factory()->create([
        'event_id' => $event->id,
        'starts_at' => now()->addDay(),
    ]);

    $attendance = app(EventCheckInService::class)->checkIn([
        'event_id' => $event->id,
        'attendance_type' => 'walk_in',
        'check_in_source' => 'kiosk',
    ]);

    expect($attendance->occurrenceId)->toBe($earlier->id)
        ->and($attendance->occurrenceId)->not->toBe($later->id);
});

it('infers the session from a session-ticketable pass without masking the occurrence', function (): void {
    $event = Event::factory()->create();
    $occurrence = EventOccurrence::factory()->create(['event_id' => $event->id]);
    $session = EventSession::factory()->create([
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
    ]);
    $registration = EventRegistration::factory()->create([
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
    ]);
    $pass = createEventPass(createEventTicketType($session), $registration, [
        'session_id' => null,
        'occurrence_id' => null,
        'status' => 'issued',
    ]);

    $attendance = app(EventCheckInService::class)->checkIn([
        'event_id' => $event->id,
        'event_registration_id' => $registration->id,
        'pass_id' => $pass->id,
    ]);

    expect($attendance->sessionId)->toBe($session->id)
        ->and($attendance->occurrenceId)->toBe($occurrence->id);
});

it('infers the occurrence for a global attendee in explicit global context', function (): void {
    $event = OwnerContext::withOwner(null, fn () => Event::factory()->create());
    $occurrence = OwnerContext::withOwner(null, fn () => EventOccurrence::factory()->create(['event_id' => $event->id]));

    $attendance = OwnerContext::withOwner(null, fn () => app(EventCheckInService::class)->checkIn([
        'event_id' => $event->id,
        'attendance_type' => 'walk_in',
    ]));

    expect($attendance->occurrenceId)->toBe($occurrence->id);
});

it('deduplicates attendee-only admissions and keeps unrelated attendees separate', function (): void {
    $event = Event::factory()->create();
    $occurrence = EventOccurrence::factory()->create(['event_id' => $event->id]);
    $firstAttendee = User::factory()->create();
    $secondAttendee = User::factory()->create();
    $service = app(EventCheckInService::class);

    $payload = [
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
        'attendee_type' => $firstAttendee->getMorphClass(),
        'attendee_id' => $firstAttendee->getKey(),
        'attendance_type' => 'walk_in',
    ];

    $first = $service->checkInWithResult($payload);
    $repeat = $service->checkInWithResult($payload);
    $other = $service->checkInWithResult([
        ...$payload,
        'attendee_type' => $secondAttendee->getMorphClass(),
        'attendee_id' => $secondAttendee->getKey(),
    ]);

    expect($first->created)->toBeTrue()
        ->and($repeat->created)->toBeFalse()
        ->and($repeat->attendance->id)->toBe($first->attendance->id)
        ->and($other->created)->toBeTrue()
        ->and($other->attendance->id)->not->toBe($first->attendance->id)
        ->and(EventAttendance::query()->count())->toBe(2);
});

it('reuses an active participant check-in', function (): void {
    $event = Event::factory()->create();
    $occurrence = EventOccurrence::factory()->create(['event_id' => $event->id]);
    $registration = EventRegistration::factory()->create([
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
    ]);
    $participant = $registration->participants()->create([
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
        'name' => 'Participant One',
        'email' => 'participant-one@example.com',
    ]);
    $service = app(EventCheckInService::class);
    $payload = [
        'event_id' => $event->id,
        'event_registration_participant_id' => $participant->id,
        'attendance_type' => 'registered',
        'check_in_source' => 'kiosk',
    ];

    $first = $service->checkInWithResult($payload);
    $second = $service->checkInWithResult($payload);

    expect($first->created)->toBeTrue()
        ->and($first->attendance->occurrenceId)->toBe($occurrence->id)
        ->and($first->attendance->registrationId)->toBe($registration->id)
        ->and($first->attendance->participantId)->toBe($participant->id)
        ->and($second->created)->toBeFalse()
        ->and($second->attendance->id)->toBe($first->attendance->id)
        ->and(EventAttendance::query()->findOrFail($first->attendance->id)->logs()->count())->toBe(1);
});

it('preserves the verifier and performer on a staff-assisted check-in', function (): void {
    $event = Event::factory()->create();
    $occurrence = EventOccurrence::factory()->create(['event_id' => $event->id]);
    $verifierId = (string) Str::uuid();

    $attendance = app(EventCheckInService::class)->checkIn([
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
        'attendance_type' => 'registered',
        'check_in_source' => 'staff_manual',
        'verified_by_user_id' => $verifierId,
        'performed_by_type' => 'user',
        'performed_by_id' => $verifierId,
    ]);
    $log = EventAttendance::query()->findOrFail($attendance->id)->logs()->first();

    expect($attendance->verifiedByUserId)->toBe($verifierId)
        ->and($log?->performed_by_type)->toBe('user')
        ->and($log?->performed_by_id)->toBe($verifierId);
});

it('rejects check-in for registrations outside the allowed lifecycle', function (): void {
    $event = Event::factory()->create();
    $occurrence = EventOccurrence::factory()->create(['event_id' => $event->id]);
    $registration = EventRegistration::factory()->create([
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
        'status' => 'pending',
    ]);

    expect(fn () => app(EventCheckInService::class)->checkIn([
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
        'event_registration_id' => $registration->id,
    ]))->toThrow(InvalidArgumentException::class, 'not eligible for check-in');
});

it('rejects check-in against an explicitly supplied occurrence that is not accepting', function (): void {
    $event = Event::factory()->create();
    $occurrence = EventOccurrence::factory()->create([
        'event_id' => $event->id,
        'status' => 'cancelled',
    ]);

    expect(fn () => app(EventCheckInService::class)->checkIn([
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
        'attendance_type' => 'walk_in',
    ]))->toThrow(InvalidArgumentException::class, 'not accepting check-ins');
});

it('rejects invalid passes during check-in', function (string $status): void {
    $event = Event::factory()->create();
    $occurrence = EventOccurrence::factory()->create(['event_id' => $event->id]);
    $registration = EventRegistration::factory()->create([
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
    ]);
    $ticketType = createEventTicketType($occurrence);
    $pass = createEventPass($ticketType, $registration, ['status' => $status]);

    expect(fn () => app(EventCheckInService::class)->checkIn([
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
        'event_registration_id' => $registration->id,
        'pass_id' => $pass->id,
    ]))->toThrow(InvalidArgumentException::class, 'not valid for check-in');
})->with(['revoked', 'pending']);

it('keeps anonymous walk-ins independent of existing attendances', function (): void {
    $event = Event::factory()->create();
    $occurrence = EventOccurrence::factory()->create(['event_id' => $event->id]);
    $service = app(EventCheckInService::class);

    $first = $service->checkIn([
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
        'attendance_type' => 'walk_in',
    ]);
    $second = $service->checkIn([
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
        'attendance_type' => 'walk_in',
    ]);

    expect($second->id)->not->toBe($first->id)
        ->and(EventAttendance::query()->count())->toBe(2);
});

it('dispatches a registration checked-in event once for a new registered attendance', function (): void {
    EventFacade::fake([RegistrationCheckedIn::class]);

    $event = Event::factory()->create();
    $occurrence = EventOccurrence::factory()->create(['event_id' => $event->id]);
    $registration = EventRegistration::factory()->create([
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
    ]);

    $payload = [
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
        'event_registration_id' => $registration->id,
    ];

    $service = app(EventCheckInService::class);
    $service->checkIn($payload);
    $service->checkIn($payload);

    EventFacade::assertDispatchedTimes(RegistrationCheckedIn::class, 1);
});

it('does not emit check-in events when the enclosing transaction rolls back', function (): void {
    EventFacade::fake([EventAttendanceCheckedIn::class, RegistrationCheckedIn::class]);

    $event = Event::factory()->create();
    $occurrence = EventOccurrence::factory()->create(['event_id' => $event->id]);
    $registration = EventRegistration::factory()->create([
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
    ]);

    expect(fn () => DB::transaction(function () use ($event, $occurrence, $registration): void {
        app(EventCheckInService::class)->checkIn([
            'event_id' => $event->id,
            'event_occurrence_id' => $occurrence->id,
            'event_registration_id' => $registration->id,
        ]);

        throw new RuntimeException('rollback');
    }))->toThrow(RuntimeException::class, 'rollback');

    expect(EventAttendance::query()->where('event_registration_id', $registration->id)->exists())->toBeFalse();
    EventFacade::assertNotDispatched(EventAttendanceCheckedIn::class);
    EventFacade::assertNotDispatched(RegistrationCheckedIn::class);
});

it('rejects a session pass at a different session and infers its assigned session', function (): void {
    $event = Event::factory()->create();
    $occurrence = EventOccurrence::factory()->create(['event_id' => $event->id]);
    $sessions = EventSession::factory()->count(2)->create([
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
    ]);
    $registration = EventRegistration::factory()->create([
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
    ]);
    $pass = createEventPass(createEventTicketType($occurrence), $registration, [
        'session_id' => $sessions[0]->id,
        'status' => 'issued',
    ]);
    $payload = [
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
        'event_registration_id' => $registration->id,
        'pass_id' => $pass->id,
    ];

    expect(fn () => app(EventCheckInService::class)->checkIn([
        ...$payload,
        'event_session_id' => $sessions[1]->id,
    ]))->toThrow(InvalidArgumentException::class, 'does not belong to the selected event session');

    expect(EventAttendance::query()->count())->toBe(0);

    $attendance = app(EventCheckInService::class)->checkIn($payload);

    expect($attendance->sessionId)->toBe($sessions[0]->id);
});

it('infers and validates the occurrence from an occurrence-ticketable pass', function (): void {
    $event = Event::factory()->create();
    $occurrence = EventOccurrence::factory()->create(['event_id' => $event->id]);
    $otherOccurrence = EventOccurrence::factory()->create(['event_id' => $event->id]);
    $registration = EventRegistration::factory()->create([
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
    ]);
    $pass = createEventPass(createEventTicketType($occurrence), $registration, [
        'occurrence_id' => null,
        'status' => 'issued',
    ]);

    $payload = [
        'event_id' => $event->id,
        'event_registration_id' => $registration->id,
        'pass_id' => $pass->id,
    ];

    expect(fn () => app(EventCheckInService::class)->checkIn([
        ...$payload,
        'event_occurrence_id' => $otherOccurrence->id,
    ]))->toThrow(InvalidArgumentException::class, 'does not belong to the selected event occurrence');

    expect(EventAttendance::query()->count())->toBe(0);

    $attendance = app(EventCheckInService::class)->checkIn([
        ...$payload,
        'event_occurrence_id' => $occurrence->id,
    ]);

    expect($attendance->occurrenceId)->toBe($occurrence->id);
});

it('records checkout and cancellation once and preserves the original audit data on replay', function (): void {
    EventFacade::fake([EventAttendanceCheckedOut::class]);

    $event = Event::factory()->create();
    $occurrence = EventOccurrence::factory()->create(['event_id' => $event->id]);
    $actor = User::factory()->create();
    $service = app(EventCheckInService::class);
    $attendance = $service->checkIn([
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
        'attendance_type' => 'walk_in',
        'notes' => 'Original attendance note',
    ]);
    $model = EventAttendance::query()->findOrFail($attendance->id);

    $service->checkOut($attendance->id, $actor);
    $checkedOutAt = $model->refresh()->checked_out_at;
    $service->checkOut($attendance->id, $actor);

    expect($checkedOutAt)->not->toBeNull()
        ->and($model->refresh()->checked_out_at?->equalTo($checkedOutAt))->toBeTrue()
        ->and($model->logs()->where('action', 'checked_out')->count())->toBe(1);
    EventFacade::assertDispatchedTimes(EventAttendanceCheckedOut::class, 1);

    $service->cancelCheckIn($attendance->id, 'Original cancellation', $actor);
    $cancelledAt = $model->refresh()->cancelled_at;
    $service->cancelCheckIn($attendance->id, 'Different retry reason', $actor);

    expect($cancelledAt)->not->toBeNull()
        ->and($model->refresh()->cancelled_at?->equalTo($cancelledAt))->toBeTrue()
        ->and($model->notes)->toBe('Original attendance note')
        ->and($model->logs()->where('action', 'cancelled_check_in')->count())->toBe(1)
        ->and($model->logs()->where('action', 'cancelled_check_in')->sole()->notes)->toBe('Original cancellation')
        ->and($model->logs()->where('action', 'cancelled_check_in')->sole()->performed_by_id)->toBe($actor->getKey());
});

it('rolls back checkout and cancellation together with their audit logs and checkout event', function (): void {
    EventFacade::fake([EventAttendanceCheckedOut::class]);

    $event = Event::factory()->create();
    $occurrence = EventOccurrence::factory()->create(['event_id' => $event->id]);
    $service = app(EventCheckInService::class);
    $attendance = $service->checkIn([
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
        'attendance_type' => 'walk_in',
    ]);
    $model = EventAttendance::query()->findOrFail($attendance->id);

    expect(fn () => $model->getConnection()->transaction(function () use ($service, $attendance): void {
        $service->checkOut($attendance->id);
        $service->cancelCheckIn($attendance->id, 'Rollback cancellation');

        throw new RuntimeException('rollback');
    }))->toThrow(RuntimeException::class, 'rollback');

    expect($model->refresh()->checked_out_at)->toBeNull()
        ->and($model->cancelled_at)->toBeNull()
        ->and($model->logs()->count())->toBe(1);
    EventFacade::assertNotDispatched(EventAttendanceCheckedOut::class);
});

it('rejects checkout of a cancelled check-in without adding an audit entry', function (): void {
    $event = Event::factory()->create();
    $occurrence = EventOccurrence::factory()->create(['event_id' => $event->id]);
    $service = app(EventCheckInService::class);
    $attendance = $service->checkIn([
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
        'attendance_type' => 'walk_in',
    ]);

    $service->cancelCheckIn($attendance->id, 'Cancelled');

    expect(fn () => $service->checkOut($attendance->id))->toThrow(InvalidArgumentException::class, 'Only an active check-in');

    $model = EventAttendance::query()->findOrFail($attendance->id);

    expect($model->checked_out_at)->toBeNull()
        ->and($model->logs()->count())->toBe(2);
});
