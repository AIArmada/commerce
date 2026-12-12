<?php

declare(strict_types=1);

use AIArmada\Events\Events\EventOccurrenceCreated;
use AIArmada\Events\Events\EventOccurrenceUpdated;
use AIArmada\Events\Features\Catalog\Actions\BatchCreateOccurrencesAction;
use AIArmada\Events\Features\Catalog\Actions\CloneEventContentsAction;
use AIArmada\Events\Features\Catalog\Actions\CreateEventOccurrenceAction;
use AIArmada\Events\Features\Catalog\Actions\DeleteCatalogScopeDependents;
use AIArmada\Events\Features\Catalog\Actions\UpdateEventOccurrenceAction;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Changes\Api\ChangesApi;
use AIArmada\Events\Features\Changes\Models\EventChangeLog;
use AIArmada\Events\Features\Registrations\Actions\DeleteRegistrationDependents;
use AIArmada\Events\Features\Registrations\Extensions\RegistrationsCloneScopeExtension;
use AIArmada\Events\Features\Registrations\Extensions\RegistrationsDeleteCascadeExtension;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    config()->set('events.owner.enabled', false);
});

it('resolves cascade and clone actions without eagerly constructing tagged extensions', function (): void {
    app()->bind(RegistrationsDeleteCascadeExtension::class, static fn () => throw new RuntimeException('Cascade extension resolved eagerly.'));
    app()->bind(RegistrationsCloneScopeExtension::class, static fn () => throw new RuntimeException('Clone extension resolved eagerly.'));

    expect(app(DeleteRegistrationDependents::class))->toBeInstanceOf(DeleteRegistrationDependents::class)
        ->and(app(DeleteCatalogScopeDependents::class))->toBeInstanceOf(DeleteCatalogScopeDependents::class)
        ->and(app(CloneEventContentsAction::class))->toBeInstanceOf(CloneEventContentsAction::class);
});

it('creates occurrences through the batch action using the create path', function (): void {
    $event = Event::factory()->create();

    $occurrences = app(BatchCreateOccurrencesAction::class)->handle(
        $event,
        [
            [
                'title' => 'Launch Day',
                'starts_at' => '2026-07-01 09:00:00',
                'ends_at' => '2026-07-01 11:00:00',
            ],
        ],
    );

    expect($occurrences)->toHaveCount(1);

    $occurrence = $occurrences->first();

    expect($occurrence)->toBeInstanceOf(EventOccurrence::class)
        ->and($occurrence?->event_id)->toBe($event->id)
        ->and($occurrence?->slug)->toBe('launch-day')
        ->and($occurrence?->status->getValue())->toBe(EventOccurrence::SCHEDULED)
        ->and($occurrence?->visibility)->toBe('public');
});

it('normalizes occurrence titles before saving', function (): void {
    $event = Event::factory()->create();

    $occurrence = app(CreateEventOccurrenceAction::class)->handle($event, [
        'title' => '  Launch   Day  ',
        'starts_at' => '2026-07-01 09:00:00',
        'ends_at' => '2026-07-01 11:00:00',
    ]);

    expect($occurrence->title)->toBe('Launch Day')
        ->and($occurrence->slug)->toBe('launch-day');
});

it('updates occurrence content and schedule through the package action', function (): void {
    Illuminate\Support\Facades\Event::fake([EventOccurrenceUpdated::class]);

    $event = Event::factory()->create();
    $occurrence = app(CreateEventOccurrenceAction::class)->handle($event, [
        'title' => 'Original Day',
        'starts_at' => '2026-07-01 09:00:00',
        'ends_at' => '2026-07-01 11:00:00',
    ]);

    $result = app(UpdateEventOccurrenceAction::class)->handle($occurrence, [
        'title' => 'Updated Day',
        'starts_at' => '2026-07-02 10:00:00',
        'ends_at' => '2026-07-02 12:00:00',
        'capacity' => 120,
    ]);

    expect($result['changes'])->toHaveKeys(['title', 'starts_at', 'ends_at', 'capacity'])
        ->and($result['occurrence']->title)->toBe('Updated Day')
        ->and($result['occurrence']->capacity)->toBe(120);

    Illuminate\Support\Facades\Event::assertDispatched(EventOccurrenceUpdated::class);
});

it('rolls back occurrence changes when the status transition fails', function (): void {
    $event = Event::factory()->create();
    $occurrence = EventOccurrence::factory()->create([
        'event_id' => $event->id,
        'status' => 'completed',
        'title' => 'Original title',
    ]);

    expect(fn () => app(UpdateEventOccurrenceAction::class)->handle($occurrence, [
        'title' => 'Should roll back',
        'status' => 'scheduled',
    ]))->toThrow(Exception::class);

    expect($occurrence->fresh()?->title)->toBe('Original title')
        ->and($occurrence->fresh()?->status->getValue())->toBe('completed');
});

it('rejects an occurrence update with an invalid time range', function (): void {
    $event = Event::factory()->create();
    $occurrence = app(CreateEventOccurrenceAction::class)->handle($event, [
        'title' => 'Day One',
        'starts_at' => '2026-07-01 09:00:00',
        'ends_at' => '2026-07-01 11:00:00',
    ]);

    app(UpdateEventOccurrenceAction::class)->handle($occurrence, [
        'starts_at' => '2026-07-01 12:00:00',
        'ends_at' => '2026-07-01 11:00:00',
    ]);
})->throws(InvalidArgumentException::class, 'Occurrence end time must be after the start time.');

it('dispatches occurrence creation only after the surrounding transaction commits', function (): void {
    Illuminate\Support\Facades\Event::fake([EventOccurrenceCreated::class]);
    $event = Event::factory()->create();

    $occurrence = DB::transaction(function () use ($event): EventOccurrence {
        $occurrence = app(CreateEventOccurrenceAction::class)->handle($event, ['title' => 'Committed occurrence']);

        Illuminate\Support\Facades\Event::assertNotDispatched(EventOccurrenceCreated::class);

        return $occurrence;
    });

    Illuminate\Support\Facades\Event::assertDispatched(EventOccurrenceCreated::class, fn (EventOccurrenceCreated $created): bool => $created->occurrenceId === (string) $occurrence->getKey());
});

it('does not dispatch occurrence creation when the surrounding transaction rolls back', function (): void {
    Illuminate\Support\Facades\Event::fake([EventOccurrenceCreated::class]);
    $event = Event::factory()->create();

    expect(fn () => DB::transaction(function () use ($event): void {
        app(CreateEventOccurrenceAction::class)->handle($event, ['title' => 'Rolled back occurrence']);

        throw new RuntimeException('Rollback occurrence');
    }))->toThrow(RuntimeException::class, 'Rollback occurrence');

    expect(EventOccurrence::query()->where('event_id', $event->id)->where('slug', 'rolled-back-occurrence')->exists())->toBeFalse();
    Illuminate\Support\Facades\Event::assertNotDispatched(EventOccurrenceCreated::class);
});

it('inherits the event visibility when an occurrence visibility is cleared', function (): void {
    $event = Event::factory()->create(['visibility' => 'private']);
    $occurrence = EventOccurrence::factory()->create(['event_id' => $event->id, 'visibility' => 'public']);

    $result = app(UpdateEventOccurrenceAction::class)->handle($occurrence, ['visibility' => null]);

    expect($result['occurrence']->visibility)->toBe('private');
});

it('commits schedule state and durable change logging atomically', function (): void {
    $event = Event::factory()->create();
    $occurrence = EventOccurrence::factory()->create([
        'event_id' => $event->id,
        'status' => 'scheduled',
    ]);

    $changes = Mockery::mock(ChangesApi::class);
    $changes->shouldReceive('dispatchChange')->once()->andThrow(new RuntimeException('Change log unavailable.'));
    app()->instance(ChangesApi::class, $changes);

    expect(fn () => app(UpdateEventOccurrenceAction::class)->handle($occurrence, ['status' => 'published']))
        ->toThrow(RuntimeException::class, 'Change log unavailable.');

    expect($occurrence->refresh()->status->getValue())->toBe('scheduled')
        ->and($occurrence->published_at)->toBeNull();
});

it('records a durable change log for successful schedule transitions', function (): void {
    $event = Event::factory()->create();
    $occurrence = EventOccurrence::factory()->create([
        'event_id' => $event->id,
        'status' => 'scheduled',
    ]);

    app(UpdateEventOccurrenceAction::class)->handle($occurrence, ['status' => 'published']);

    expect(EventChangeLog::query()
        ->where('event_occurrence_id', $occurrence->id)
        ->where('change_type', 'published')
        ->exists())->toBeTrue();
});

it('validates schedule times, timezones, and initial lifecycle state timestamps', function (): void {
    $event = Event::factory()->create();
    $action = app(CreateEventOccurrenceAction::class);

    expect(fn () => $action->handle($event, ['title' => 'Invalid time', 'starts_at' => 'not-a-time']))
        ->toThrow(ValidationException::class)
        ->and(fn () => $action->handle($event, ['title' => 'Invalid zone', 'timezone' => 'Not/AZone']))
        ->toThrow(ValidationException::class)
        ->and(fn () => $action->handle($event, ['title' => 'Invalid status', 'status' => 'not-a-status']))
        ->toThrow(ValidationException::class);

    $published = $action->handle($event, [
        'title' => 'Published on creation',
        'status' => 'published',
    ]);

    expect($published->status->getValue())->toBe('published')
        ->and($published->published_at)->not->toBeNull();
});

it('rejects deleting the last occurrence of a published event before removing its dependents', function (): void {
    $event = Event::factory()->create(['status' => 'published', 'published_at' => now()]);
    $first = EventOccurrence::factory()->create(['event_id' => $event->id]);
    $second = EventOccurrence::factory()->create(['event_id' => $event->id]);

    expect($first->delete())->toBeTrue();
    expect(fn (): mixed => $second->delete())->toThrow(ValidationException::class);

    expect($event->occurrences()->whereKey($second)->exists())->toBeTrue();

    expect($event->delete())->toBeTrue()
        ->and(EventOccurrence::query()->whereKey($second)->exists())->toBeFalse();
});

it('permits removing the last occurrence from an unpublished event', function (): void {
    $event = Event::factory()->create(['status' => 'draft', 'published_at' => null]);
    $occurrence = EventOccurrence::factory()->create(['event_id' => $event->id]);

    expect($occurrence->delete())->toBeTrue()
        ->and($event->occurrences()->exists())->toBeFalse();
});
