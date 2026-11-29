<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Events\EventSessionCancelled;
use AIArmada\Events\Events\EventSessionCompleted;
use AIArmada\Events\Events\EventSessionCreated;
use AIArmada\Events\Events\EventSessionDelayed;
use AIArmada\Events\Events\EventSessionDeleted;
use AIArmada\Events\Events\EventSessionPostponed;
use AIArmada\Events\Events\EventSessionRescheduled;
use AIArmada\Events\Events\EventSessionUpdated;
use AIArmada\Events\Features\Catalog\Actions\CloneEventSessionAction;
use AIArmada\Events\Features\Catalog\Actions\CreateEventSessionAction;
use AIArmada\Events\Features\Catalog\Actions\DeleteEventSessionAction;
use AIArmada\Events\Features\Catalog\Actions\UpdateEventSessionAction;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Catalog\Models\EventSession;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    $this->event = Event::factory()->create();
    $this->occurrence = EventOccurrence::factory()->create([
        'event_id' => $this->event->id,
        'timezone' => 'UTC',
        'delivery_mode' => 'in_person',
    ]);
});

it('creates a session under an occurrence', function (): void {
    Illuminate\Support\Facades\Event::fake([EventSessionCreated::class]);

    $session = app(CreateEventSessionAction::class)->handle(
        $this->occurrence,
        [
            'title' => 'Keynote Address',
            'starts_at' => '2026-07-01 09:00:00',
            'ends_at' => '2026-07-01 10:30:00',
            'capacity' => 100,
        ],
    );

    expect($session)
        ->exists->toBeTrue()
        ->title->toBe('Keynote Address')
        ->event_id->toBe($this->event->id)
        ->event_occurrence_id->toBe($this->occurrence->id)
        ->capacity->toBe(100);

    expect($session->status->getValue())->toBe('scheduled');

    Illuminate\Support\Facades\Event::assertDispatched(EventSessionCreated::class, fn (EventSessionCreated $e) => $e->sessionId === (string) $session->getKey());
});

it('normalizes session content when creating a session', function (): void {
    $session = app(CreateEventSessionAction::class)->handle(
        $this->occurrence,
        [
            'title' => '  Opening   Keynote  ',
            'summary' => '   ',
            'description' => '  Opening keynote details  ',
            'starts_at' => '2026-07-01 09:00:00',
            'ends_at' => '2026-07-01 10:30:00',
        ],
    );

    expect($session->title)->toBe('Opening Keynote')
        ->and($session->slug)->toBe('opening-keynote')
        ->and($session->summary)->toBeNull()
        ->and($session->description)->toBe('Opening keynote details');
});

it('creates a session with auto-generated slug and sort order', function (): void {
    EventSession::factory()->create([
        'event_id' => $this->event->id,
        'event_occurrence_id' => $this->occurrence->id,
        'sort_order' => 5,
        'starts_at' => CarbonImmutable::parse('2026-07-01 09:00:00'),
        'ends_at' => CarbonImmutable::parse('2026-07-01 10:00:00'),
    ]);

    $session = app(CreateEventSessionAction::class)->handle(
        $this->occurrence,
        ['title' => 'Workshop B'],
    );

    expect($session->slug)->toBe('workshop-b')
        ->and($session->sort_order)->toBe(6);
});

it('generates a slug when the slug input is blank', function (): void {
    $session = app(CreateEventSessionAction::class)->handle(
        $this->occurrence,
        [
            'title' => 'Workshop C',
            'slug' => '',
            'starts_at' => '2026-07-01 09:00:00',
            'ends_at' => '2026-07-01 10:00:00',
        ],
    );

    expect($session->slug)->toBe('workshop-c');
});

it('uniquifies duplicate session slugs within the event', function (): void {
    $first = app(CreateEventSessionAction::class)->handle(
        $this->occurrence,
        [
            'title' => 'Keynote',
            'starts_at' => '2026-07-01 09:00:00',
            'ends_at' => '2026-07-01 10:00:00',
        ],
    );

    $second = app(CreateEventSessionAction::class)->handle(
        $this->occurrence,
        [
            'title' => 'Keynote',
            'starts_at' => '2026-07-01 11:00:00',
            'ends_at' => '2026-07-01 12:00:00',
        ],
    );

    expect($first->slug)->toBe('keynote')
        ->and($second->slug)->toBe('keynote-2');
});

it('increments suffixes across repeated session title collisions', function (): void {
    $action = app(CreateEventSessionAction::class);

    $slugs = [];

    foreach ([9, 11, 13] as $hour) {
        $slugs[] = $action->handle(
            $this->occurrence,
            [
                'title' => 'Keynote',
                'starts_at' => sprintf('2026-07-01 %02d:00:00', $hour),
                'ends_at' => sprintf('2026-07-01 %02d:30:00', $hour),
            ],
        )->slug;
    }

    expect($slugs)->toBe(['keynote', 'keynote-2', 'keynote-3']);
});

it('uniquifies explicit session slugs containing like wildcards', function (): void {
    $action = app(CreateEventSessionAction::class);

    $slugs = [];

    foreach ([9, 11, 13] as $hour) {
        $slugs[] = $action->handle(
            $this->occurrence,
            [
                'title' => 'Underscore Session',
                'slug' => 'session_1',
                'starts_at' => sprintf('2026-07-01 %02d:00:00', $hour),
                'ends_at' => sprintf('2026-07-01 %02d:30:00', $hour),
            ],
        )->slug;
    }

    expect($slugs)->toBe(['session_1', 'session_1-2', 'session_1-3']);

    $percent = $action->handle(
        $this->occurrence,
        [
            'title' => 'Percent Session',
            'slug' => '100%_live',
            'starts_at' => '2026-07-02 09:00:00',
            'ends_at' => '2026-07-02 10:00:00',
        ],
    );

    $percentRepeat = $action->handle(
        $this->occurrence,
        [
            'title' => 'Percent Session Repeat',
            'slug' => '100%_live',
            'starts_at' => '2026-07-02 11:00:00',
            'ends_at' => '2026-07-02 12:00:00',
        ],
    );

    expect($percent->slug)->toBe('100%_live')
        ->and($percentRepeat->slug)->toBe('100%_live-2');
});

it('uniquifies explicit session slugs containing backslashes', function (): void {
    $action = app(CreateEventSessionAction::class);

    $first = $action->handle(
        $this->occurrence,
        [
            'title' => 'Backslash Session',
            'slug' => 'track\a',
            'starts_at' => '2026-07-01 09:00:00',
            'ends_at' => '2026-07-01 10:00:00',
        ],
    );

    $second = $action->handle(
        $this->occurrence,
        [
            'title' => 'Backslash Session Repeat',
            'slug' => 'track\a',
            'starts_at' => '2026-07-01 11:00:00',
            'ends_at' => '2026-07-01 12:00:00',
        ],
    );

    expect($first->slug)->toBe('track\a')
        ->and($second->slug)->toBe('track\a-2');
});

it('allows the same session slug in different events', function (): void {
    $otherEvent = Event::factory()->create();
    $otherOccurrence = EventOccurrence::factory()->create(['event_id' => $otherEvent->id]);

    $first = app(CreateEventSessionAction::class)->handle(
        $this->occurrence,
        [
            'title' => 'Shared Title',
            'starts_at' => '2026-07-01 09:00:00',
            'ends_at' => '2026-07-01 10:00:00',
        ],
    );

    $second = app(CreateEventSessionAction::class)->handle(
        $otherOccurrence,
        [
            'title' => 'Shared Title',
            'starts_at' => '2026-07-01 09:00:00',
            'ends_at' => '2026-07-01 10:00:00',
        ],
    );

    expect($first->slug)->toBe('shared-title')
        ->and($second->slug)->toBe('shared-title');
});

it('validates session title is required', function (): void {
    app(CreateEventSessionAction::class)->handle($this->occurrence, []);
})->throws(InvalidArgumentException::class, 'Session title is required.');

it('validates session end time is after start time', function (): void {
    app(CreateEventSessionAction::class)->handle(
        $this->occurrence,
        [
            'title' => 'Bad Session',
            'starts_at' => '2026-07-01 10:00:00',
            'ends_at' => '2026-07-01 09:00:00',
        ],
    );
})->throws(InvalidArgumentException::class, 'Session end time must be after the start time.');

it('updates a session and dispatches updated event', function (): void {
    Illuminate\Support\Facades\Event::fake([EventSessionUpdated::class]);

    $session = EventSession::factory()->create([
        'event_id' => $this->event->id,
        'event_occurrence_id' => $this->occurrence->id,
        'title' => 'Original Title',
        'capacity' => 50,
        'starts_at' => CarbonImmutable::parse('2026-07-01 09:00:00'),
        'ends_at' => CarbonImmutable::parse('2026-07-01 10:00:00'),
    ]);

    $result = app(UpdateEventSessionAction::class)->handle($session, [
        'title' => 'Updated Title',
        'capacity' => 100,
    ]);

    expect($result['changes'])->toHaveKeys(['title', 'capacity'])
        ->and($result['session']->title)->toBe('Updated Title')
        ->and($result['session']->capacity)->toBe(100);

    Illuminate\Support\Facades\Event::assertDispatched(EventSessionUpdated::class);
});

it('tracks status changes via change chain', function (): void {
    $session = EventSession::factory()->create([
        'event_id' => $this->event->id,
        'event_occurrence_id' => $this->occurrence->id,
        'status' => 'scheduled',
        'starts_at' => CarbonImmutable::parse('2026-07-01 09:00:00'),
        'ends_at' => CarbonImmutable::parse('2026-07-01 10:00:00'),
    ]);

    app(UpdateEventSessionAction::class)->handle($session, [
        'status' => 'cancelled',
        'status_reason' => 'Speaker unavailable',
    ]);

    expect($session->fresh()->changeLogs)->toHaveCount(1)
        ->and($session->fresh()->cancelled_at)->not->toBeNull()
        ->and($session->fresh()->status->getValue())->toBe('cancelled');
});

it('tracks rescheduled status changes via change chain and timestamps', function (): void {
    $session = EventSession::factory()->create([
        'event_id' => $this->event->id,
        'event_occurrence_id' => $this->occurrence->id,
        'status' => 'scheduled',
        'starts_at' => CarbonImmutable::parse('2026-07-01 09:00:00'),
        'ends_at' => CarbonImmutable::parse('2026-07-01 10:00:00'),
    ]);

    app(UpdateEventSessionAction::class)->handle($session, [
        'status' => 'rescheduled',
    ]);

    expect($session->fresh()->changeLogs)->toHaveCount(1)
        ->and($session->fresh()->rescheduled_at)->not->toBeNull()
        ->and($session->fresh()->status->getValue())->toBe('rescheduled');
});

it('does not dispatch change chain for non-status updates', function (): void {
    $session = EventSession::factory()->create([
        'event_id' => $this->event->id,
        'event_occurrence_id' => $this->occurrence->id,
        'starts_at' => CarbonImmutable::parse('2026-07-01 09:00:00'),
        'ends_at' => CarbonImmutable::parse('2026-07-01 10:00:00'),
    ]);

    app(UpdateEventSessionAction::class)->handle($session, [
        'summary' => 'New summary text',
    ]);

    expect($session->fresh()->changeLogs)->toHaveCount(0);
});

it('normalizes editable session content during updates', function (): void {
    $session = EventSession::factory()->create([
        'event_id' => $this->event->id,
        'event_occurrence_id' => $this->occurrence->id,
        'title' => 'Original Title',
        'summary' => 'Original summary',
        'description' => 'Original description',
        'starts_at' => CarbonImmutable::parse('2026-07-01 09:00:00'),
        'ends_at' => CarbonImmutable::parse('2026-07-01 10:00:00'),
    ]);

    $result = app(UpdateEventSessionAction::class)->handle($session, [
        'title' => '  Closing   Panel  ',
        'summary' => '   ',
        'description' => '  Updated description  ',
    ]);

    expect($result['session']->title)->toBe('Closing Panel')
        ->and($result['session']->summary)->toBeNull()
        ->and($result['session']->description)->toBe('Updated description');
});

it('rolls back session changes when the status transition fails', function (): void {
    $session = EventSession::factory()->create([
        'event_id' => $this->event->id,
        'event_occurrence_id' => $this->occurrence->id,
        'status' => 'completed',
        'title' => 'Original title',
    ]);

    expect(fn () => app(UpdateEventSessionAction::class)->handle($session, [
        'title' => 'Should roll back',
        'status' => 'scheduled',
    ]))->toThrow(Exception::class);

    expect($session->fresh()?->title)->toBe('Original title')
        ->and($session->fresh()?->status->getValue())->toBe('completed');
});

it('rejects blank session titles during updates', function (): void {
    $session = EventSession::factory()->create([
        'event_id' => $this->event->id,
        'event_occurrence_id' => $this->occurrence->id,
        'title' => 'Original Title',
        'starts_at' => CarbonImmutable::parse('2026-07-01 09:00:00'),
        'ends_at' => CarbonImmutable::parse('2026-07-01 10:00:00'),
    ]);

    app(UpdateEventSessionAction::class)->handle($session, [
        'title' => '   ',
    ]);
})->throws(InvalidArgumentException::class, 'Session title is required.');

it('supports lifecycle transitions on sessions', function (): void {
    $startsAt = CarbonImmutable::parse('2026-07-01 09:00:00');
    $endsAt = CarbonImmutable::parse('2026-07-01 10:00:00');
    Illuminate\Support\Facades\Event::fake([
        EventSessionCancelled::class,
        EventSessionCompleted::class,
        EventSessionDelayed::class,
        EventSessionPostponed::class,
        EventSessionRescheduled::class,
    ]);

    $createSession = function () use ($startsAt, $endsAt): EventSession {
        return EventSession::factory()->create([
            'event_id' => $this->event->id,
            'event_occurrence_id' => $this->occurrence->id,
            'status' => 'published',
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
        ]);
    };

    $delayed = $createSession();
    $delayed->delay('Traffic on the route', $startsAt->addHour());

    expect($delayed->fresh()->status->getValue())->toBe('delayed')
        ->and($delayed->fresh()->delayed_at)->not->toBeNull()
        ->and($delayed->fresh()->changeLogs)->toHaveCount(1);
    Illuminate\Support\Facades\Event::assertDispatched(
        EventSessionDelayed::class,
        fn (EventSessionDelayed $event): bool => $event->sessionId === (string) $delayed->getKey()
            && $event->expectedStartsAt?->toDateTimeString() === $startsAt->addHour()->toDateTimeString(),
    );

    $postponed = $createSession();
    $postponed->postpone('Venue unavailable');

    expect($postponed->fresh()->status->getValue())->toBe('postponed')
        ->and($postponed->fresh()->postponed_at)->not->toBeNull()
        ->and($postponed->fresh()->changeLogs)->toHaveCount(1);
    Illuminate\Support\Facades\Event::assertDispatched(
        EventSessionPostponed::class,
        fn (EventSessionPostponed $event): bool => $event->sessionId === (string) $postponed->getKey(),
    );

    $cancelled = $createSession();
    $cancelled->cancel('Speaker unavailable');

    expect($cancelled->fresh()->status->getValue())->toBe('cancelled')
        ->and($cancelled->fresh()->cancelled_at)->not->toBeNull()
        ->and($cancelled->fresh()->changeLogs)->toHaveCount(1);
    Illuminate\Support\Facades\Event::assertDispatched(
        EventSessionCancelled::class,
        fn (EventSessionCancelled $event): bool => $event->sessionId === (string) $cancelled->getKey(),
    );

    $completed = $createSession();
    $completed->complete();

    expect($completed->fresh()->status->getValue())->toBe('completed')
        ->and($completed->fresh()->completed_at)->not->toBeNull()
        ->and($completed->fresh()->changeLogs)->toHaveCount(1);
    Illuminate\Support\Facades\Event::assertDispatched(
        EventSessionCompleted::class,
        fn (EventSessionCompleted $event): bool => $event->sessionId === (string) $completed->getKey(),
    );

    $rescheduled = $createSession();
    $rescheduled->reschedule($startsAt->addDay(), $endsAt->addDay());

    expect($rescheduled->fresh()->status->getValue())->toBe('rescheduled')
        ->and($rescheduled->fresh()->starts_at)->toEqual($startsAt->addDay())
        ->and($rescheduled->fresh()->ends_at)->toEqual($endsAt->addDay())
        ->and($rescheduled->fresh()->rescheduled_at)->not->toBeNull()
        ->and($rescheduled->fresh()->changeLogs)->toHaveCount(1);
    Illuminate\Support\Facades\Event::assertDispatched(
        EventSessionRescheduled::class,
        fn (EventSessionRescheduled $event): bool => $event->sessionId === (string) $rescheduled->getKey()
            && $event->previousStartsAt?->toDateTimeString() === $startsAt->toDateTimeString()
            && $event->startsAt->toDateTimeString() === $startsAt->addDay()->toDateTimeString(),
    );
});

it('archives a session on delete', function (): void {
    Illuminate\Support\Facades\Event::fake([EventSessionDeleted::class]);

    $session = EventSession::factory()->create([
        'event_id' => $this->event->id,
        'event_occurrence_id' => $this->occurrence->id,
        'starts_at' => CarbonImmutable::parse('2026-07-01 09:00:00'),
        'ends_at' => CarbonImmutable::parse('2026-07-01 10:00:00'),
    ]);

    app(DeleteEventSessionAction::class)->handle($session);

    $fresh = $session->fresh();
    expect($fresh->status->getValue())->toBe('archived')
        ->and($fresh->archived_at)->not->toBeNull();

    Illuminate\Support\Facades\Event::assertDispatched(EventSessionDeleted::class, fn (EventSessionDeleted $e) => $e->sessionId === (string) $session->getKey());
});

it('clones a session with new slug', function (): void {
    Illuminate\Support\Facades\Event::fake([EventSessionCreated::class]);

    $session = EventSession::factory()->create([
        'event_id' => $this->event->id,
        'event_occurrence_id' => $this->occurrence->id,
        'title' => 'Original Session',
        'slug' => 'original-session',
        'capacity' => 50,
        'sort_order' => 3,
        'starts_at' => CarbonImmutable::parse('2026-07-01 09:00:00'),
        'ends_at' => CarbonImmutable::parse('2026-07-01 10:00:00'),
    ]);

    $clone = app(CloneEventSessionAction::class)->handle($session);

    expect($clone)
        ->exists->toBeTrue()
        ->title->toBe('Original Session (Copy)')
        ->slug->not->toBe('original-session')
        ->capacity->toBe(50)
        ->event_id->toBe($this->event->id)
        ->starts_at->toEqual($session->starts_at)
        ->ends_at->toEqual($session->ends_at)
        ->id->not->toBe($session->id);

    expect($clone->status->getValue())->toBe('scheduled');

    Illuminate\Support\Facades\Event::assertDispatched(EventSessionCreated::class, fn (EventSessionCreated $e) => $e->sessionId === (string) $clone->getKey());
});

it('clones a session with overridden attributes', function (): void {
    $startsAt = CarbonImmutable::parse('2026-07-01 09:00:00');
    $endsAt = CarbonImmutable::parse('2026-07-01 10:00:00');

    $session = EventSession::factory()->create([
        'event_id' => $this->event->id,
        'event_occurrence_id' => $this->occurrence->id,
        'title' => 'Original',
        'capacity' => 50,
        'starts_at' => $startsAt,
        'ends_at' => $endsAt,
    ]);

    $clone = app(CloneEventSessionAction::class)->handle($session, [
        'title' => 'Custom Clone',
        'capacity' => 200,
        'starts_at' => $startsAt->addDay(),
        'ends_at' => $endsAt->addDay(),
    ]);

    expect($clone)
        ->title->toBe('Custom Clone')
        ->capacity->toBe(200)
        ->starts_at->toEqual($startsAt->addDay());
});

it('normalizes cloned session content', function (): void {
    $session = EventSession::factory()->create([
        'event_id' => $this->event->id,
        'event_occurrence_id' => $this->occurrence->id,
        'title' => 'Original',
        'summary' => 'Original summary',
        'description' => 'Original description',
        'starts_at' => CarbonImmutable::parse('2026-07-01 09:00:00'),
        'ends_at' => CarbonImmutable::parse('2026-07-01 10:00:00'),
    ]);

    $clone = app(CloneEventSessionAction::class)->handle($session, [
        'title' => '  Panel   Discussion  ',
        'slug' => 'panel-discussion-copy',
        'summary' => '  <strong>Panel summary</strong>  ',
        'description' => '  Panel details  ',
    ]);

    expect($clone)
        ->title->toBe('Panel Discussion')
        ->slug->toBe('panel-discussion-copy')
        ->summary->toBe('Panel summary')
        ->description->toBe('Panel details');
});

it('rejects cross-tenant session writes', function (): void {
    $originalOwnerEnabled = config('events.features.owner.enabled');
    $originalOwnerIncludeGlobal = config('events.features.owner.include_global');
    $originalOwnerAutoAssign = config('events.features.owner.auto_assign_on_create');

    config()->set('events.features.owner.enabled', true);
    config()->set('events.features.owner.include_global', false);
    config()->set('events.features.owner.auto_assign_on_create', true);

    try {
        $ownerA = User::factory()->create();
        $ownerB = User::factory()->create();

        $occurrence = OwnerContext::withOwner($ownerA, function (): EventOccurrence {
            $event = Event::factory()->create();

            return EventOccurrence::factory()->create([
                'event_id' => $event->id,
                'timezone' => 'UTC',
                'delivery_mode' => 'in_person',
            ]);
        });

        $session = OwnerContext::withOwner($ownerA, function () use ($occurrence): EventSession {
            return app(CreateEventSessionAction::class)->handle($occurrence, [
                'title' => 'Owner A Session',
            ]);
        });

        expect(function () use ($ownerB, $occurrence): void {
            OwnerContext::withOwner($ownerB, function () use ($occurrence): void {
                app(CreateEventSessionAction::class)->handle($occurrence, [
                    'title' => 'Cross Tenant Session',
                ]);
            });
        })->toThrow(AuthorizationException::class);

        expect(function () use ($ownerB, $session): void {
            OwnerContext::withOwner($ownerB, function () use ($session): void {
                app(UpdateEventSessionAction::class)->handle($session, [
                    'title' => 'Cross Tenant Update',
                ]);
            });
        })->toThrow(AuthorizationException::class);

        expect(function () use ($ownerB, $session): void {
            OwnerContext::withOwner($ownerB, function () use ($session): void {
                app(CloneEventSessionAction::class)->handle($session, [
                    'title' => 'Cross Tenant Clone',
                ]);
            });
        })->toThrow(AuthorizationException::class);

        expect(function () use ($ownerB, $session): void {
            OwnerContext::withOwner($ownerB, function () use ($session): void {
                app(DeleteEventSessionAction::class)->handle($session);
            });
        })->toThrow(AuthorizationException::class);
    } finally {
        config()->set('events.features.owner.enabled', $originalOwnerEnabled);
        config()->set('events.features.owner.include_global', $originalOwnerIncludeGlobal);
        config()->set('events.features.owner.auto_assign_on_create', $originalOwnerAutoAssign);
    }
});

it('ignores direct event reassignment when updating a session', function (): void {
    $eventA = Event::factory()->create();
    $occurrenceA = EventOccurrence::factory()->create([
        'event_id' => $eventA->id,
        'timezone' => 'UTC',
        'delivery_mode' => 'in_person',
    ]);
    $eventB = Event::factory()->create();
    $occurrenceB = EventOccurrence::factory()->create([
        'event_id' => $eventB->id,
        'timezone' => 'UTC',
        'delivery_mode' => 'in_person',
    ]);

    $session = app(CreateEventSessionAction::class)->handle($occurrenceA, [
        'title' => 'Original Session',
        'starts_at' => '2026-07-01 09:00:00',
        'ends_at' => '2026-07-01 10:00:00',
    ]);

    $result = app(UpdateEventSessionAction::class)->handle($session, [
        'title' => 'Retitled Session',
        'event_id' => $eventB->id,
        'event_occurrence_id' => $occurrenceB->id,
    ]);

    expect($result['session']->event_id)->toBe($eventA->id)
        ->and($result['session']->event_occurrence_id)->toBe($occurrenceA->id)
        ->and($result['changes'])->toHaveKey('title')
        ->and($result['changes'])->not->toHaveKey('event_id')
        ->and($result['changes'])->not->toHaveKey('event_occurrence_id');
});

it('does not dispatch session creation when the surrounding transaction rolls back', function (): void {
    Illuminate\Support\Facades\Event::fake([EventSessionCreated::class]);

    expect(fn () => DB::transaction(function (): void {
        app(CreateEventSessionAction::class)->handle($this->occurrence, ['title' => 'Rolled back session']);

        Illuminate\Support\Facades\Event::assertNotDispatched(EventSessionCreated::class);

        throw new RuntimeException('Rollback session');
    }))->toThrow(RuntimeException::class, 'Rollback session');

    expect(EventSession::query()->where('event_occurrence_id', $this->occurrence->id)->where('slug', 'rolled-back-session')->exists())->toBeFalse();
    Illuminate\Support\Facades\Event::assertNotDispatched(EventSessionCreated::class);
});

it('inherits occurrence visibility when session visibility is cleared', function (): void {
    $this->occurrence->update(['visibility' => 'private']);
    $session = EventSession::factory()->create([
        'event_id' => $this->event->id,
        'event_occurrence_id' => $this->occurrence->id,
        'visibility' => 'public',
    ]);

    $result = app(UpdateEventSessionAction::class)->handle($session, ['visibility' => null]);

    expect($result['session']->visibility)->toBe('private');
});

it('rejects duplicate session slugs within an event but allows reuse across events', function (): void {
    $action = app(CreateEventSessionAction::class);
    $first = $action->handle($this->occurrence, ['title' => 'First session']);
    $second = $action->handle($this->occurrence, ['title' => 'Second session']);
    $otherEvent = Event::factory()->create();
    $otherOccurrence = EventOccurrence::factory()->create(['event_id' => $otherEvent->id]);
    $other = $action->handle($otherOccurrence, ['title' => 'Other session']);

    $update = app(UpdateEventSessionAction::class);

    expect(fn () => $update->handle($second, ['slug' => $first->slug]))
        ->toThrow(ValidationException::class);

    expect($second->refresh()->slug)->toBe('second-session')
        ->and($update->handle($other, ['slug' => $first->slug])['session']->slug)->toBe($first->slug);
});

it('does not dispatch session lifecycle events from rolled back transactions', function (): void {
    Illuminate\Support\Facades\Event::fake([EventSessionCancelled::class]);

    $session = EventSession::factory()->create([
        'event_id' => $this->event->id,
        'event_occurrence_id' => $this->occurrence->id,
        'status' => 'scheduled',
    ]);

    expect(fn () => DB::transaction(function () use ($session): void {
        $session->cancel('Cancelled inside transaction');

        Illuminate\Support\Facades\Event::assertNotDispatched(EventSessionCancelled::class);

        throw new RuntimeException('Rollback cancellation');
    }))->toThrow(RuntimeException::class, 'Rollback cancellation');

    expect($session->refresh()->status->getValue())->toBe('scheduled');
    Illuminate\Support\Facades\Event::assertNotDispatched(EventSessionCancelled::class);
});

it('normalizes blank session slugs and validates schedule values on update', function (): void {
    $session = app(CreateEventSessionAction::class)->handle($this->occurrence, [
        'title' => 'Original title',
        'slug' => 'original-title',
        'starts_at' => '2026-07-01 09:00:00',
        'ends_at' => '2026-07-01 10:00:00',
    ]);

    $updated = app(UpdateEventSessionAction::class)->handle($session, [
        'title' => 'Renamed Session',
        'slug' => '   ',
    ])['session'];

    expect($updated->slug)->toBe('renamed-session');

    expect(fn () => app(UpdateEventSessionAction::class)->handle($session, ['starts_at' => 'not-a-time']))
        ->toThrow(ValidationException::class)
        ->and(fn () => app(UpdateEventSessionAction::class)->handle($session, ['timezone' => 'Not/AZone']))
        ->toThrow(ValidationException::class);
});
