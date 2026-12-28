<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Contacting\Data\ContactMethodData;
use AIArmada\Events\Contracts\EventChangeNoticeNotificationDispatcher;
use AIArmada\Events\Contracts\EventCheckInService;
use AIArmada\Events\Contracts\EventRegistrationScopeResolver;
use AIArmada\Events\Contracts\RegistrationServiceInterface;
use AIArmada\Events\Data\EventChangeNoticeNotificationData;
use AIArmada\Events\Data\EventRegistrationScopeData;
use AIArmada\Events\Events\EventAttendanceCheckedIn;
use AIArmada\Events\Events\EventChangeNoticePublished;
use AIArmada\Events\Events\EventRegistrationCancelled;
use AIArmada\Events\Events\EventRegistrationCompleted;
use AIArmada\Events\Events\EventRegistrationCreated;
use AIArmada\Events\Events\EventRegistrationRefunded;
use AIArmada\Events\Events\EventRegistrationRefundPending;
use AIArmada\Events\Events\EventRegistrationRefundRestored;
use AIArmada\Events\Events\EventRegistrationRejected;
use AIArmada\Events\Events\EventRegistrationWaitlisted;
use AIArmada\Events\Events\RegistrationCheckedIn;
use AIArmada\Events\Exceptions\EventCapacityExceededException;
use AIArmada\Events\Features\Attendance\Actions\RecordParticipantCheckInAction;
use AIArmada\Events\Features\Attendance\Api\AttendanceApi;
use AIArmada\Events\Features\Attendance\Api\ParticipantAttendanceData;
use AIArmada\Events\Features\Attendance\Models\EventAttendance;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Catalog\Models\EventSession;
use AIArmada\Events\Features\Changes\Actions\DefaultEventChangeNoticeWorkflow;
use AIArmada\Events\Features\Changes\Actions\DispatchEventChangeNoticeNotificationsAction;
use AIArmada\Events\Features\Changes\Models\EventChangeLog;
use AIArmada\Events\Features\Registrations\Actions\PromoteWaitlistedRegistrationsAction;
use AIArmada\Events\Features\Registrations\Actions\RegisterForFreeAction;
use AIArmada\Events\Features\Registrations\Api\RegistrationsApi;
use AIArmada\Events\Features\Registrations\Models\EventRegistration;
use AIArmada\Events\Features\Registrations\Policies\EventRegistrationPolicy;
use AIArmada\Events\Features\Registrations\Queries\RegistrationCapacityQuery;
use AIArmada\Ticketing\Data\PricingMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event as EventFacade;
use Illuminate\Support\Str;

beforeEach(function (): void {
    config()->set('events.owner.enabled', false);
    config()->set('contacting.owner.enabled', false);
    config()->set('ticketing.owner.enabled', false);
    config()->set('events.features.free_only.auto_derive_pricing_from_ticket_types', true);
    config()->set('events.notifications.welcome.enabled', false);
});

it('cancels only cancellable bundle children when the parent registration is cancelled', function (): void {
    $event = Event::factory()->create();
    $parent = EventRegistration::factory()->create([
        'event_id' => $event->id,
        'status' => 'confirmed',
        'is_bundle_root' => true,
    ]);

    $children = [];

    foreach (['pending', 'waitlisted', 'confirmed', 'rejected', 'checked_in', 'refund_pending', 'cancelled'] as $status) {
        $children[$status] = EventRegistration::factory()->create([
            'event_id' => $event->id,
            'parent_registration_id' => $parent->id,
            'status' => $status,
        ]);
    }

    app(RegistrationServiceInterface::class)->cancel((string) $parent->getKey(), 'Parent cancelled');

    expect($parent->fresh()->status->getValue())->toBe('cancelled')
        ->and($children['pending']->fresh()->status->getValue())->toBe('cancelled')
        ->and($children['waitlisted']->fresh()->status->getValue())->toBe('cancelled')
        ->and($children['confirmed']->fresh()->status->getValue())->toBe('cancelled')
        ->and($children['rejected']->fresh()->status->getValue())->toBe('rejected')
        ->and($children['checked_in']->fresh()->status->getValue())->toBe('checked_in')
        ->and($children['refund_pending']->fresh()->status->getValue())->toBe('refund_pending')
        ->and($children['cancelled']->fresh()->status->getValue())->toBe('cancelled');
});

it('requires an authenticated owner to list registrations', function (): void {
    config()->set('events.owner.enabled', true);

    $owner = User::factory()->create();
    $other = User::factory()->create();
    $policy = new EventRegistrationPolicy;

    expect($policy->viewAny(null))->toBeFalse()
        ->and($policy->viewAny('guest'))->toBeFalse();

    OwnerContext::withOwner($owner, function () use ($owner, $other, $policy): void {
        expect($policy->viewAny($owner))->toBeTrue()
            ->and($policy->viewAny($other))->toBeFalse();
    });

    config()->set('events.owner.enabled', false);

    expect($policy->viewAny(null))->toBeFalse();
});

it('excludes bundle children from their parent capacity scope', function (): void {
    $event = Event::factory()->free()->published()->create();
    $occurrence = EventOccurrence::factory()->create([
        'event_id' => $event->id,
        'capacity' => 2,
    ]);
    $session = EventSession::factory()->create([
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
        'capacity' => 2,
    ]);

    $parent = EventRegistration::factory()->create([
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
        'event_session_id' => $session->id,
        'status' => 'confirmed',
        'total_participants' => 1,
        'is_bundle_root' => true,
    ]);
    EventRegistration::factory()->create([
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
        'event_session_id' => $session->id,
        'parent_registration_id' => $parent->id,
        'status' => 'confirmed',
        'total_participants' => 1,
    ]);

    $query = app(RegistrationCapacityQuery::class);

    expect($query->reserved($event->id, $occurrence->id, $session->id))->toBe(1)
        ->and($query->remaining($event->id, $occurrence->id, $session->id, 2))->toBe(1);
});

it('counts bundle children when they consume a different capacity scope than their parent', function (): void {
    $event = Event::factory()->free()->published()->create();
    $occurrence = EventOccurrence::factory()->create(['event_id' => $event->id]);

    $parent = EventRegistration::factory()->create([
        'event_id' => $event->id,
        'status' => 'confirmed',
        'total_participants' => 1,
        'is_bundle_root' => true,
    ]);
    EventRegistration::factory()->create([
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
        'parent_registration_id' => $parent->id,
        'status' => 'confirmed',
        'total_participants' => 1,
    ]);

    $query = app(RegistrationCapacityQuery::class);

    expect($query->reserved($event->id, null, null))->toBe(1)
        ->and($query->reserved($event->id, $occurrence->id, null))->toBe(1);
});

it('converts an active did_not_attend attendance into a check-in', function (): void {
    EventFacade::fake([EventAttendanceCheckedIn::class, RegistrationCheckedIn::class]);

    $event = Event::factory()->create();
    $occurrence = EventOccurrence::factory()->create(['event_id' => $event->id]);
    $registration = EventRegistration::factory()->create([
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
        'status' => 'confirmed',
    ]);
    $participant = $registration->participants()->create([
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
        'name' => 'Participant One',
    ]);
    $attendance = EventAttendance::factory()->create([
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
        'event_registration_id' => $registration->id,
        'event_registration_participant_id' => $participant->id,
        'attendance_type' => 'did_not_attend',
        'checked_in_at' => null,
    ]);

    $result = app(EventCheckInService::class)->checkInWithResult([
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
        'event_registration_participant_id' => $participant->id,
        'attendance_type' => 'attended',
    ]);

    $updated = EventAttendance::query()->findOrFail($attendance->id);

    expect($result->created)->toBeTrue()
        ->and($result->attendance->id)->toBe((string) $attendance->id)
        ->and($updated->attendance_type)->toBe('attended')
        ->and($updated->checked_in_at)->not->toBeNull()
        ->and($updated->logs()->where('action', 'checked_in')->count())->toBe(1);

    EventFacade::assertDispatched(EventAttendanceCheckedIn::class);
    EventFacade::assertDispatched(RegistrationCheckedIn::class);
});

it('re-resolves registration scope capacity after acquiring the scope lock', function (): void {
    $event = Event::factory()->free()->published()->create();
    $occurrence = EventOccurrence::factory()->create([
        'event_id' => $event->id,
        'capacity' => null,
    ]);
    $resolver = app(EventRegistrationScopeResolver::class);
    $fresh = $resolver->resolve('occurrence', (string) $occurrence->getKey());
    $stale = new EventRegistrationScopeData(
        eventId: $fresh->eventId,
        occurrenceId: $fresh->occurrenceId,
        sessionId: $fresh->sessionId,
        pricingMode: $fresh->pricingMode,
        registrationMode: $fresh->registrationMode,
        shouldIssuePasses: $fresh->shouldIssuePasses,
        capacity: 5,
    );
    $upToDate = new EventRegistrationScopeData(
        eventId: $fresh->eventId,
        occurrenceId: $fresh->occurrenceId,
        sessionId: $fresh->sessionId,
        pricingMode: $fresh->pricingMode,
        registrationMode: $fresh->registrationMode,
        shouldIssuePasses: $fresh->shouldIssuePasses,
        capacity: 1,
    );
    $fake = new class($stale, $upToDate) implements EventRegistrationScopeResolver
    {
        public int $calls = 0;

        public function __construct(
            private readonly EventRegistrationScopeData $stale,
            private readonly EventRegistrationScopeData $fresh,
        ) {}

        public function resolve(string $targetType, string $targetId): EventRegistrationScopeData
        {
            $this->calls++;

            return $this->calls === 1 ? $this->stale : $this->fresh;
        }
    };
    app()->instance(EventRegistrationScopeResolver::class, $fake);

    expect(fn () => app(RegisterForFreeAction::class)->execute(
        'occurrence',
        (string) $occurrence->getKey(),
        participants: [
            ['name' => 'First', 'is_primary' => true],
            ['name' => 'Second', 'is_primary' => false],
        ],
    ))->toThrow(EventCapacityExceededException::class);

    expect($fake->calls)->toBe(2)
        ->and(EventRegistration::query()->count())->toBe(0);
});

it('re-validates free mode after acquiring the scope lock', function (): void {
    $event = Event::factory()->free()->published()->create();
    $occurrence = EventOccurrence::factory()->create(['event_id' => $event->id]);
    $resolver = app(EventRegistrationScopeResolver::class);
    $fresh = $resolver->resolve('occurrence', (string) $occurrence->getKey());
    $stale = new EventRegistrationScopeData(
        eventId: $fresh->eventId,
        occurrenceId: $fresh->occurrenceId,
        sessionId: $fresh->sessionId,
        pricingMode: PricingMode::Paid,
        registrationMode: $fresh->registrationMode,
        shouldIssuePasses: $fresh->shouldIssuePasses,
        capacity: $fresh->capacity,
    );
    $fake = new class($stale, $fresh) implements EventRegistrationScopeResolver
    {
        public int $calls = 0;

        public function __construct(
            private readonly EventRegistrationScopeData $stale,
            private readonly EventRegistrationScopeData $fresh,
        ) {}

        public function resolve(string $targetType, string $targetId): EventRegistrationScopeData
        {
            $this->calls++;

            return $this->calls === 1 ? $this->stale : $this->fresh;
        }
    };
    app()->instance(EventRegistrationScopeResolver::class, $fake);

    $ids = app(RegisterForFreeAction::class)->execute(
        'occurrence',
        (string) $occurrence->getKey(),
        participants: [['name' => 'Alice', 'is_primary' => true]],
    );

    expect($ids)->toHaveCount(1)
        ->and($fake->calls)->toBeGreaterThanOrEqual(2);
});

it('enforces capacity when approving a waitlisted registration', function (): void {
    $event = Event::factory()->free()->published()->create();
    $occurrence = EventOccurrence::factory()->create([
        'event_id' => $event->id,
        'capacity' => 1,
    ]);
    EventRegistration::factory()->create([
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
        'status' => 'confirmed',
        'total_participants' => 1,
    ]);
    $waitlisted = EventRegistration::factory()->create([
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
        'status' => 'waitlisted',
        'waitlisted_at' => now()->subMinute(),
        'total_participants' => 1,
    ]);

    expect(fn () => app(RegistrationServiceInterface::class)->approve((string) $waitlisted->getKey()))
        ->toThrow(EventCapacityExceededException::class);

    expect($waitlisted->fresh()->status->getValue())->toBe('waitlisted');
});

it('allows approving a pending registration that already consumes capacity', function (): void {
    $event = Event::factory()->free()->published()->create();
    $occurrence = EventOccurrence::factory()->create([
        'event_id' => $event->id,
        'capacity' => 1,
    ]);
    $pending = EventRegistration::factory()->create([
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
        'status' => 'pending',
        'total_participants' => 1,
    ]);

    app(RegistrationServiceInterface::class)->approve((string) $pending->getKey());

    expect($pending->fresh()->status->getValue())->toBe('confirmed');
});

it('clears refund-pending metadata when approving out of refund_pending', function (): void {
    $event = Event::factory()->create();
    $registration = EventRegistration::factory()->create([
        'event_id' => $event->id,
        'status' => 'confirmed',
        'approved_at' => now()->subDay(),
        'metadata' => ['custom' => 'keep'],
    ]);
    $approvedAt = $registration->fresh()->approved_at;
    $service = app(RegistrationServiceInterface::class);

    $service->markRefundPending((string) $registration->getKey(), 'Retry payment');
    $service->approve((string) $registration->getKey());

    $approved = $registration->fresh();

    expect($approved->status->getValue())->toBe('confirmed')
        ->and($approved->refund_pending_at)->toBeNull()
        ->and($approved->approved_at)->toEqual($approvedAt)
        ->and(data_get($approved->metadata, 'refund.original_status'))->toBeNull()
        ->and(data_get($approved->metadata, 'refund'))->toBeNull()
        ->and(data_get($approved->metadata, 'custom'))->toBe('keep');
});

it('defers registration lifecycle events until after the transaction commits', function (
    string $eventClass,
    string $initialStatus,
    string $targetStatus,
    string $method,
    array $arguments,
    ?array $metadata,
): void {
    EventFacade::fake([$eventClass]);

    $event = Event::factory()->create();
    $registration = EventRegistration::factory()->create([
        'event_id' => $event->id,
        'status' => $initialStatus,
        'metadata' => $metadata,
    ]);
    $service = app(RegistrationServiceInterface::class);

    expect(fn () => DB::transaction(function () use ($service, $registration, $method, $arguments): void {
        $service->{$method}((string) $registration->getKey(), ...$arguments);

        throw new RuntimeException('rollback');
    }))->toThrow(RuntimeException::class, 'rollback');

    expect($registration->fresh()->status->getValue())->toBe($initialStatus);
    EventFacade::assertNotDispatched($eventClass);

    $service->{$method}((string) $registration->getKey(), ...$arguments);

    expect($registration->fresh()->status->getValue())->toBe($targetStatus);
    EventFacade::assertDispatched($eventClass);
})->with([
    'cancelled' => [EventRegistrationCancelled::class, 'confirmed', 'cancelled', 'cancel', ['Changed mind'], null],
    'rejected' => [EventRegistrationRejected::class, 'pending', 'rejected', 'reject', ['Not eligible'], null],
    'waitlisted' => [EventRegistrationWaitlisted::class, 'pending', 'waitlisted', 'waitlist', [], null],
    'completed' => [EventRegistrationCompleted::class, 'confirmed', 'completed', 'complete', [], null],
    'refunded' => [EventRegistrationRefunded::class, 'confirmed', 'refunded', 'refund', ['Refunded'], null],
    'refund pending' => [EventRegistrationRefundPending::class, 'confirmed', 'refund_pending', 'markRefundPending', ['Retry'], null],
    'refund restored' => [EventRegistrationRefundRestored::class, 'refund_pending', 'confirmed', 'restoreFromRefundPending', ['Recovered'], ['refund' => ['original_status' => 'confirmed']]],
]);

it('defers order-item registration creation events until after commit', function (): void {
    EventFacade::fake([EventRegistrationCreated::class]);

    $event = Event::factory()->create();

    expect(fn () => DB::transaction(function () use ($event): void {
        app(RegistrationServiceInterface::class)->createFromOrderItem([
            'event_id' => $event->id,
            'registration_type' => 'individual',
            'quantity' => 1,
        ]);

        throw new RuntimeException('rollback');
    }))->toThrow(RuntimeException::class, 'rollback');

    expect(EventRegistration::query()->where('event_id', $event->id)->count())->toBe(0);
    EventFacade::assertNotDispatched(EventRegistrationCreated::class);

    app(RegistrationServiceInterface::class)->createFromOrderItem([
        'event_id' => $event->id,
        'registration_type' => 'individual',
        'quantity' => 1,
    ]);

    EventFacade::assertDispatched(EventRegistrationCreated::class);
});

it('dispatches registration creation synchronously inside an enclosing transaction', function (): void {
    EventFacade::fake([EventRegistrationCreated::class]);

    $event = Event::factory()->create();

    expect(fn () => DB::transaction(function () use ($event): void {
        app(RegistrationServiceInterface::class)->register([
            'event_id' => $event->id,
            'registration_type' => 'individual',
            'status' => 'pending',
            'source' => 'website',
            'total_participants' => 1,
        ]);

        EventFacade::assertDispatched(EventRegistrationCreated::class);

        throw new RuntimeException('rollback');
    }))->toThrow(RuntimeException::class, 'rollback');

    expect(EventRegistration::query()->where('event_id', $event->id)->count())->toBe(0);
});

it('eager loads participant contact methods for registration participant queries', function (): void {
    $event = Event::factory()->create();
    $registration = EventRegistration::factory()->create(['event_id' => $event->id]);

    for ($index = 0; $index < 5; $index++) {
        $participant = $registration->participants()->create([
            'event_id' => $event->id,
            'name' => "Participant {$index}",
            'is_primary' => $index === 0,
        ]);
        $participant->addContactMethod(ContactMethodData::email("participant-{$index}@example.com"));
    }

    $statements = [];

    DB::listen(static function ($query) use (&$statements): void {
        $statements[] = $query->sql;
    });

    $participants = app(RegistrationsApi::class)->participantsForRegistration((string) $registration->getKey());
    $contactQueries = array_filter(
        $statements,
        static fn (string $sql): bool => str_contains($sql, 'contact_methods'),
    );

    expect($participants)->toHaveCount(5)
        ->and($participants[0]?->email)->toBe('participant-0@example.com')
        ->and($contactQueries)->toHaveCount(1);

    $first = app(RegistrationsApi::class)->findParticipant($participants[0]->id);
    $contactQueriesAfterFind = array_filter(
        $statements,
        static fn (string $sql): bool => str_contains($sql, 'contact_methods'),
    );

    expect($first?->email)->toBe('participant-0@example.com')
        ->and($contactQueriesAfterFind)->toHaveCount(2);
});

it('checks attendance evidence without per-participant contact method queries', function (): void {
    $event = Event::factory()->create();
    $registration = EventRegistration::factory()->create(['event_id' => $event->id]);

    for ($index = 0; $index < 5; $index++) {
        $participant = $registration->participants()->create([
            'event_id' => $event->id,
            'name' => "Participant {$index}",
        ]);
        $participant->addContactMethod(ContactMethodData::email("evidence-{$index}@example.com"));
    }

    $statements = [];

    DB::listen(static function ($query) use (&$statements): void {
        $statements[] = $query->sql;
    });

    $hasEvidence = app(AttendanceApi::class)->hasAttendanceEvidence((string) $registration->getKey());
    $contactQueries = array_filter(
        $statements,
        static fn (string $sql): bool => str_contains($sql, 'contact_methods'),
    );

    expect($hasEvidence)->toBeFalse()
        ->and($contactQueries)->toHaveCount(1);
});

it('emits check-in logs and events for event-level participant check-ins', function (): void {
    EventFacade::fake([EventAttendanceCheckedIn::class, RegistrationCheckedIn::class]);

    $event = Event::factory()->create();
    $registration = EventRegistration::factory()->create([
        'event_id' => $event->id,
        'status' => 'confirmed',
    ]);
    $participant = $registration->participants()->create([
        'event_id' => $event->id,
        'name' => 'Event Level Participant',
    ]);

    $result = app(RecordParticipantCheckInAction::class)->handle(new ParticipantAttendanceData(
        eventId: $event->id,
        participantId: (string) $participant->getKey(),
        actorId: (string) Str::uuid(),
        actorType: 'operator',
    ));
    $attendance = EventAttendance::query()->findOrFail($result->attendanceId);

    expect($result->created)->toBeTrue()
        ->and($result->registrationId)->toBe((string) $registration->getKey())
        ->and($attendance->attendance_type)->toBe('attended')
        ->and($attendance->checked_in_at)->not->toBeNull()
        ->and($attendance->logs()->where('action', 'checked_in')->count())->toBe(1);

    EventFacade::assertDispatched(EventAttendanceCheckedIn::class);
    EventFacade::assertDispatched(RegistrationCheckedIn::class);
});

it('emits check-in logs and events when converting a did_not_attend participant attendance', function (): void {
    EventFacade::fake([EventAttendanceCheckedIn::class, RegistrationCheckedIn::class]);

    $event = Event::factory()->create();
    $occurrence = EventOccurrence::factory()->create(['event_id' => $event->id]);
    $registration = EventRegistration::factory()->create([
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
        'status' => 'confirmed',
    ]);
    $participant = $registration->participants()->create([
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
        'name' => 'Absent Participant',
    ]);
    $attendance = EventAttendance::factory()->create([
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
        'event_registration_id' => $registration->id,
        'event_registration_participant_id' => $participant->id,
        'attendance_type' => 'did_not_attend',
        'checked_in_at' => null,
    ]);

    $result = app(RecordParticipantCheckInAction::class)->handle(new ParticipantAttendanceData(
        eventId: $event->id,
        participantId: (string) $participant->getKey(),
        actorId: (string) Str::uuid(),
        actorType: 'operator',
        occurrenceId: $occurrence->id,
    ));
    $updated = EventAttendance::query()->findOrFail($attendance->id);

    expect($result->created)->toBeTrue()
        ->and($result->attendanceId)->toBe((string) $attendance->id)
        ->and($updated->attendance_type)->toBe('attended')
        ->and($updated->checked_in_at)->not->toBeNull()
        ->and($updated->logs()->where('action', 'checked_in')->count())->toBe(1);

    EventFacade::assertDispatched(EventAttendanceCheckedIn::class);
    EventFacade::assertDispatched(RegistrationCheckedIn::class);
});

it('deletes only the selected registration subtree with the recursive deletion CTE', function (): void {
    $event = Event::factory()->create();
    $parent = EventRegistration::factory()->create(['event_id' => $event->id]);
    $target = EventRegistration::factory()->create([
        'event_id' => $event->id,
        'parent_registration_id' => $parent->id,
    ]);
    $grandchild = EventRegistration::factory()->create([
        'event_id' => $event->id,
        'parent_registration_id' => $target->id,
    ]);
    $sibling = EventRegistration::factory()->create([
        'event_id' => $event->id,
        'parent_registration_id' => $parent->id,
    ]);

    $statements = [];

    DB::listen(static function ($query) use (&$statements): void {
        $statements[] = $query->sql;
    });

    expect($target->delete())->toBeTrue()
        ->and(EventRegistration::query()->whereKey([$target->id, $grandchild->id])->count())->toBe(0)
        ->and(EventRegistration::query()->whereKey([$parent->id, $sibling->id])->count())->toBe(2)
        ->and(array_filter($statements, static fn (string $sql): bool => str_contains($sql, 'WITH RECURSIVE')))->not->toBeEmpty();
});

it('writes the published notice reason to the change log reason column', function (): void {
    EventFacade::fake([EventChangeNoticePublished::class]);

    $event = Event::factory()->create();
    $changeLog = EventChangeLog::factory()->create([
        'event_id' => $event->id,
        'reason' => 'Initial reason',
    ]);

    app(DefaultEventChangeNoticeWorkflow::class)->publishNotice((string) $changeLog->getKey(), [
        'reason' => 'Updated public reason',
        'channel' => 'email',
    ]);

    $changeLog->refresh();

    expect($changeLog->reason)->toBe('Updated public reason')
        ->and(data_get($changeLog->metadata, 'reason'))->toBe('Updated public reason')
        ->and(data_get($changeLog->metadata, 'channel'))->toBe('email');
});

it('falls back to the metadata reason when dispatching a notice with no column reason', function (): void {
    $dispatcher = new class implements EventChangeNoticeNotificationDispatcher
    {
        public ?EventChangeNoticeNotificationData $notice = null;

        public function dispatch(EventChangeNoticeNotificationData $notice): void
        {
            $this->notice = $notice;
        }
    };
    app()->instance(EventChangeNoticeNotificationDispatcher::class, $dispatcher);

    $event = Event::factory()->create();
    $changeLog = EventChangeLog::factory()->create([
        'event_id' => $event->id,
        'reason' => null,
        'impact_level' => 'critical',
        'metadata' => ['reason' => 'Reason stored in metadata'],
    ]);

    app(DispatchEventChangeNoticeNotificationsAction::class)->handle((string) $changeLog->getKey());

    expect($dispatcher->notice?->message)->toBe('Reason stored in metadata')
        ->and($dispatcher->notice?->eventId)->toBe($event->id);
});

it('issues passes when promoting a waitlisted registration in a pass-issuing scope', function (): void {
    $event = Event::factory()->free()->published()->create([
        'issue_passes_for_free' => true,
    ]);
    $occurrence = EventOccurrence::factory()->create(['event_id' => $event->id]);
    $registration = EventRegistration::factory()->create([
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
        'status' => 'waitlisted',
        'waitlisted_at' => now()->subMinute(),
    ]);

    app(PromoteWaitlistedRegistrationsAction::class)->handle((string) $registration->getKey());

    $promoted = $registration->fresh();

    expect($promoted->status->getValue())->toBe('confirmed')
        ->and($promoted->passes()->count())->toBe(1);
});

it('does not issue passes when promoting a waitlisted registration in an opted-out scope', function (): void {
    $event = Event::factory()->free()->published()->create([
        'issue_passes_for_free' => true,
    ]);
    $occurrence = EventOccurrence::factory()->create([
        'event_id' => $event->id,
        'issue_passes_for_free' => false,
    ]);
    $registration = EventRegistration::factory()->create([
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
        'status' => 'waitlisted',
        'waitlisted_at' => now()->subMinute(),
    ]);

    app(PromoteWaitlistedRegistrationsAction::class)->handle((string) $registration->getKey());

    $promoted = $registration->fresh();

    expect($promoted->status->getValue())->toBe('confirmed')
        ->and($promoted->passes()->count())->toBe(0);
});

it('preserves original attendance notes when cancelling a check-in', function (): void {
    $event = Event::factory()->create();
    $occurrence = EventOccurrence::factory()->create(['event_id' => $event->id]);
    $service = app(EventCheckInService::class);
    $attendance = $service->checkIn([
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
        'attendance_type' => 'walk_in',
        'notes' => 'Original attendance note',
    ]);

    $service->cancelCheckIn($attendance->id, 'Duplicate scan');

    $model = EventAttendance::query()->findOrFail($attendance->id);

    expect($model->notes)->toBe('Original attendance note')
        ->and($model->logs()->where('action', 'cancelled_check_in')->sole()->notes)->toBe('Duplicate scan');
});

it('rejects answers missing required non-null fields before persisting a registration', function (): void {
    $event = Event::factory()->create();

    expect(fn () => app(RegistrationServiceInterface::class)->register([
        'event_id' => $event->id,
        'registration_type' => 'individual',
        'status' => 'pending',
        'source' => 'website',
        'total_participants' => 1,
        'answers' => [['field_key' => 'meal']],
    ]))->toThrow(InvalidArgumentException::class, 'question');

    expect(fn () => app(RegistrationServiceInterface::class)->register([
        'event_id' => $event->id,
        'registration_type' => 'individual',
        'status' => 'pending',
        'source' => 'website',
        'total_participants' => 1,
        'answers' => [['field_key' => ' ', 'question' => 'Meal']],
    ]))->toThrow(InvalidArgumentException::class, 'field_key');

    expect(EventRegistration::query()->where('event_id', $event->id)->exists())->toBeFalse();
});
