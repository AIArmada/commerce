<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Contracts\EventLifecycleWorkflow;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Governance\Actions\DefaultEventSubmissionConverter;
use AIArmada\Events\Features\Governance\Models\EventSubmission;

it('creates a draft event with an occurrence', function (): void {
    $event = Event::factory()->create();
    $occurrence = EventOccurrence::factory()->create(['event_id' => $event->id]);

    expect($event->fresh()->status->getValue())->toBe(Event::DRAFT)
        ->and($event->occurrences()->pluck('id')->all())->toBe([$occurrence->getKey()])
        ->and($occurrence->fresh()->event_id)->toBe($event->id);
});

it('normalizes submission content when converting a submission', function (): void {
    $originalOwnerEnabled = config('events.owner.enabled');
    config()->set('events.owner.enabled', false);

    try {
        $target = User::factory()->create();
        $submission = EventSubmission::query()->create([
            'submitter_type' => $target->getMorphClass(),
            'submitter_id' => $target->getKey(),
            'target_type' => $target->getMorphClass(),
            'target_id' => $target->getKey(),
            'submission_data' => [
                'title' => '  Ramadan   Lecture  ',
                'summary' => '   ',
                'description' => '  Event description  ',
                'starts_at' => '2026-07-01 09:00:00',
                'ends_at' => '2026-07-01 10:00:00',
            ],
            'status' => 'pending',
            'submitted_at' => now(),
        ]);

        $eventId = app(DefaultEventSubmissionConverter::class)->convert((string) $submission->getKey());

        $event = Event::query()->findOrFail($eventId);

        expect($event->title)->toBe('Ramadan Lecture')
            ->and($event->summary)->toBeNull()
            ->and($event->description)->toBe('Event description');

        $occurrence = $event->occurrences()->first();

        expect($occurrence?->title)->toBe('Ramadan Lecture');
    } finally {
        config()->set('events.owner.enabled', $originalOwnerEnabled);
    }
});

it('rolls back submission conversion when a classification references an existing occurrence', function (): void {
    $target = User::factory()->create();
    $existing = EventOccurrence::factory()->create();
    OwnerContext::withOwner($target, function () use ($target, $existing): void {
        $submission = EventSubmission::query()->create([
            'submitter_type' => $target->getMorphClass(),
            'submitter_id' => $target->getKey(),
            'target_type' => $target->getMorphClass(),
            'target_id' => $target->getKey(),
            'submission_data' => [
                'title' => 'Invalid classification submission',
                'classifications' => [
                    ['taxonomy_code' => 'topic', 'term_code' => 'invalid', 'event_occurrence_id' => $existing->getKey()],
                ],
            ],
            'status' => 'pending',
            'submitted_at' => now(),
        ]);

        expect(fn () => app(DefaultEventSubmissionConverter::class)->convert((string) $submission->getKey()))
            ->toThrow(InvalidArgumentException::class, 'Submission classifications must belong to the new event');

        expect(Event::query()->where('title', 'Invalid classification submission')->exists())->toBeFalse()
            ->and($submission->fresh()->status->getValue())->toBe('pending');
    });
});

it('creates an event with owner polymorphic reference', function (): void {
    $owner = User::query()->create([
        'name' => 'Event Owner',
        'email' => 'event-owner-' . uniqid() . '@example.com',
        'password' => 'secret',
    ]);

    $event = OwnerContext::withOwner($owner, function (): Event {
        return Event::factory()->create();
    });

    expect($event->owner_type)->toBe($owner->getMorphClass())
        ->and($event->owner_id)->toBe((string) $owner->getKey());
});

it('cancels event and creates change log', function (): void {
    $event = Event::factory()->create(['status' => 'published']);

    app(EventLifecycleWorkflow::class)->cancel('event', (string) $event->getKey(), 'Test cancellation');
    $event->refresh();

    expect($event->status->getValue())->toBe('cancelled');
    expect($event->cancelled_at)->not->toBeNull();
    expect($event->changeLogs)->toHaveCount(1);
});
