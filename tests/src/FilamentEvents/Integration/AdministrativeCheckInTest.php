<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Contracts\EventAdministrativeCheckIn;
use AIArmada\Events\Contracts\EventCheckInService;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Catalog\Models\EventSession;
use AIArmada\Events\Features\Registrations\Models\EventRegistration;
use Illuminate\Auth\Access\AuthorizationException;

it('rejects unauthorized operators for both administrative check-in paths before writing attendance', function (): void {
    config(['events.features.owner.enabled' => true, 'events.features.owner.auto_assign_on_create' => true]);
    $owner = User::factory()->create();
    $outsider = User::factory()->create();

    OwnerContext::withOwner($owner, function () use ($outsider): void {
        $event = Event::factory()->create();
        $occurrence = EventOccurrence::factory()->create(['event_id' => $event->id]);
        $registration = EventRegistration::factory()->create(['event_id' => $event->id, 'event_occurrence_id' => $occurrence->id]);
        $pass = createEventPass(createEventTicketType($event), $registration);

        $service = Mockery::mock(EventCheckInService::class);
        $service->shouldNotReceive('checkInWithResult');
        app()->instance(EventCheckInService::class, $service);

        $admin = app(EventAdministrativeCheckIn::class);

        expect(fn () => $admin->checkInPass($pass->id, $outsider))->toThrow(AuthorizationException::class)
            ->and(fn () => $admin->checkInWalkIn($event->id, $outsider))->toThrow(AuthorizationException::class)
            ->and(fn () => $admin->checkInWalkIn($event->id, null))->toThrow(AuthorizationException::class);
    });
});

it('preserves the pass session scope for administrative check-in', function (): void {
    config(['events.features.owner.enabled' => true, 'events.features.owner.auto_assign_on_create' => true]);
    $owner = User::factory()->create();

    OwnerContext::withOwner($owner, function () use ($owner): void {
        $event = Event::factory()->create();
        $occurrence = EventOccurrence::factory()->create(['event_id' => $event->id]);
        $session = EventSession::factory()->create([
            'event_id' => $event->id,
            'event_occurrence_id' => $occurrence->id,
        ]);
        $registration = EventRegistration::factory()->create([
            'event_id' => $event->id,
            'event_occurrence_id' => $occurrence->id,
            'event_session_id' => $session->id,
        ]);
        $pass = createEventPass(createEventTicketType($session), $registration, [
            'occurrence_id' => $occurrence->id,
            'session_id' => $session->id,
        ]);

        $result = app(EventAdministrativeCheckIn::class)->checkInPass((string) $pass->getKey(), $owner);

        expect($result->attendance->occurrenceId)->toBe($occurrence->id)
            ->and($result->attendance->sessionId)->toBe($session->id)
            ->and($result->attendance->registrationId)->toBe($registration->id);
    });
});

it('uses walk-in lifecycle eligibility for administrative walk-ins', function (): void {
    config([
        'events.features.owner.enabled' => true,
        'events.features.owner.auto_assign_on_create' => true,
        'events.lifecycle.occurrence.check_in_accepting_statuses' => ['live'],
        'events.lifecycle.occurrence.walk_in_accepting_statuses' => ['published'],
    ]);
    $owner = User::factory()->create();

    OwnerContext::withOwner($owner, function () use ($owner): void {
        $event = Event::factory()->create();
        EventOccurrence::factory()->create(['event_id' => $event->id, 'status' => 'published']);

        $result = app(EventAdministrativeCheckIn::class)->checkInWalkIn($event->id, $owner, 'Walk In');

        expect($result->created)->toBeTrue()
            ->and($result->attendance->attendanceType)->toBe('walk_in');
    });
});
