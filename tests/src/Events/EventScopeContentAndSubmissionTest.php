<?php

declare(strict_types=1);

use AIArmada\Events\Features\Catalog\Actions\DeleteEventSeriesAction;
use AIArmada\Events\Features\Catalog\Actions\SaveEventSeriesAction;
use AIArmada\Events\Features\Catalog\Actions\SyncEventReferencesAction;
use AIArmada\Events\Features\Catalog\Actions\SyncEventScopeContentAction;
use AIArmada\Events\Features\Catalog\Actions\SyncEventSeriesMembershipAction;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Catalog\Models\EventAudience;
use AIArmada\Events\Features\Catalog\Models\EventLink;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Catalog\Models\EventReference;
use AIArmada\Events\Features\Catalog\Models\EventSeries;
use AIArmada\Events\Features\Catalog\Models\EventSeriesItem;
use AIArmada\Events\Features\Catalog\Models\EventSeriesRule;
use AIArmada\Events\Features\Governance\Actions\CreateScopedEventSubmissionAction;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Event as EventFacade;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

it('synchronizes explicitly selected content groups without modifying another event scope', function (): void {
    config()->set('events.owner.enabled', false);

    $event = Event::factory()->create();
    $occurrence = EventOccurrence::factory()->create(['event_id' => $event->id]);
    $writer = app(SyncEventScopeContentAction::class);
    $writer->handle($event, ['external' => 'https://example.com/event'], ['age' => ['adult']]);
    $writer->handle($occurrence, ['external' => 'https://example.com/date'], ['age' => ['adult', 'child']], true, true);
    $writer->handle($occurrence, ['external' => 'https://example.com/date'], ['age' => ['adult', 'child']], true, true);

    expect(EventLink::query()->where('event_id', $event->id)->count())->toBe(2)
        ->and(EventAudience::query()->where('event_occurrence_id', $occurrence->id)->count())->toBe(2);

    $writer->handle($occurrence, ['external' => null], ['age' => ['child']]);

    expect(EventLink::query()->where('event_occurrence_id', $occurrence->id)->exists())->toBeFalse()
        ->and(EventLink::query()->where('event_id', $event->id)->whereNull('event_occurrence_id')->count())->toBe(1)
        ->and(EventAudience::query()->where('event_occurrence_id', $occurrence->id)->pluck('value')->all())->toBe(['child']);
});

it('creates a pending submission with the actual persisted occurrence identity', function (): void {
    config()->set('events.owner.enabled', false);

    $event = Event::factory()->create();
    $occurrence = EventOccurrence::factory()->create(['event_id' => $event->id]);
    $submission = app(CreateScopedEventSubmissionAction::class)->handle($occurrence, null, ['notes' => 'review']);

    expect($submission->event_id)->toBe($event->id)
        ->and($submission->event_occurrence_id)->toBe($occurrence->id)
        ->and($submission->event_session_id)->toBeNull()
        ->and($submission->status->getValue())->toBe('pending')
        ->and($submission->submission_data)->toBe(['notes' => 'review']);
});

it('does not publish or delete private references during public reference synchronization', function (): void {
    config()->set('events.owner.enabled', false);

    $event = Event::factory()->create();
    $reference = Event::factory()->create();
    $writer = app(SyncEventReferencesAction::class);
    $writer->handle($event, Event::class, [$reference->id], 'related_event', 'private');
    $private = EventReference::query()->where('event_id', $event->id)->sole();

    $writer->handle($event, Event::class, [$reference->id], 'related_event', 'public');
    $writer->handle($event, Event::class, [], 'related_event', 'public');

    expect(EventReference::query()->where('event_id', $event->id)->sole()->id)->toBe($private->id)
        ->and($private->refresh()->visibility)->toBe('private');
});

it('synchronizes event series membership without changing occurrence membership', function (): void {
    config()->set('events.owner.enabled', false);

    $event = Event::factory()->create();
    $occurrence = EventOccurrence::factory()->create(['event_id' => $event->id]);
    $series = EventSeries::factory()->create();
    $other = EventSeries::factory()->create();
    $item = EventSeriesItem::factory()->create([
        'event_series_id' => $series->id,
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
        'seriesable_type' => EventOccurrence::class,
        'seriesable_id' => $occurrence->id,
    ]);

    $action = app(SyncEventSeriesMembershipAction::class);
    $action->handle($event, [$series->id, $other->id]);
    $action->handle($event, [$other->id]);
    $action->handle($event, [$other->id]);

    expect(EventSeriesItem::query()->where('event_id', $event->id)->whereNull('event_occurrence_id')->sole()->event_series_id)->toBe($other->id)
        ->and($item->fresh()?->event_occurrence_id)->toBe($occurrence->id);
});

it('leaves restricted links intact when synchronizing or clearing public links', function (): void {
    config()->set('events.owner.enabled', false);
    $event = Event::factory()->create();
    $private = EventLink::factory()->create([
        'event_id' => $event->id,
        'link_type' => 'streaming',
        'url' => 'https://example.com/private',
        'visibility' => 'private',
    ]);
    $writer = app(SyncEventScopeContentAction::class);

    $writer->handle($event, ['streaming' => 'https://example.com/public']);

    expect(EventLink::query()->where('event_id', $event->id)->where('visibility', 'public')->sole()->url)->toBe('https://example.com/public')
        ->and($private->refresh()->url)->toBe('https://example.com/private')
        ->and($private->visibility)->toBe('private');

    $writer->handle($event, ['streaming' => null]);

    expect(EventLink::query()->where('event_id', $event->id)->sole()->id)->toBe($private->id)
        ->and($private->refresh()->visibility)->toBe('private');
});

it('rolls back series deletion when a dependent model vetoes deletion', function (): void {
    config()->set('events.owner.enabled', false);
    $series = EventSeries::factory()->create();
    $event = Event::factory()->create();
    $item = EventSeriesItem::factory()->create([
        'event_series_id' => $series->id,
        'event_id' => $event->id,
        'seriesable_type' => $event->getMorphClass(),
        'seriesable_id' => $event->id,
    ]);
    $rule = EventSeriesRule::factory()->create(['event_series_id' => $series->id]);

    EventSeriesRule::deleting(static fn (): bool => false);

    expect(fn () => app(DeleteEventSeriesAction::class)->handle(new EventSeries, $series->id))
        ->toThrow(RuntimeException::class, 'Event series rule deletion was vetoed.');

    expect($series->fresh())->not->toBeNull()
        ->and($item->fresh())->not->toBeNull()
        ->and($rule->fresh())->not->toBeNull();
});

it('persists series attributes through the canonical catalog writer', function (): void {
    config()->set('events.owner.enabled', false);
    $action = app(SaveEventSeriesAction::class);
    $series = $action->handle(new EventSeries, [
        'title' => 'Canonical series',
        'slug' => 'canonical-series',
        'series_type' => 'recurring',
        'visibility' => 'public',
        'status' => 'active',
    ]);

    $updated = $action->handle($series, ['title' => 'Updated series']);

    expect($updated->id)->toBe($series->id)
        ->and($updated->title)->toBe('Updated series')
        ->and($updated->slug)->toBe('canonical-series');
    expect(fn () => $action->handle(new EventSeries, [
        'title' => 'Duplicate',
        'slug' => 'canonical-series',
    ]))->toThrow(ValidationException::class);
});

it('uses the configured event morph identity for series membership and replay', function (): void {
    config()->set('events.owner.enabled', false);
    $previous = Relation::morphMap();
    Relation::morphMap(['mapped-event' => Event::class]);

    try {
        $event = Event::factory()->create();
        $series = EventSeries::factory()->create();
        $action = app(SyncEventSeriesMembershipAction::class);
        $action->handle($event, [$series->id]);
        $action->handle($event, [$series->id]);

        $item = EventSeriesItem::query()->where('event_id', $event->id)->sole();

        expect($item->seriesable_type)->toBe('mapped-event')
            ->and($item->seriesable?->getKey())->toBe($event->id);

        $action->handle($event, []);

        expect(EventSeriesItem::query()->whereKey($item->id)->exists())->toBeFalse();
    } finally {
        Relation::morphMap($previous, false);
    }
});

it('translates a slug conflict after the precheck and rolls back the savepoint', function (): void {
    config()->set('events.owner.enabled', false);
    $slug = 'series-conflict-' . Str::random(12);
    $attributes = [
        'title' => 'Concurrent series',
        'slug' => $slug,
        'series_type' => 'recurring',
        'visibility' => 'public',
        'status' => 'active',
    ];
    $eventName = 'eloquent.creating: ' . EventSeries::class;
    EventFacade::listen($eventName, static function (EventSeries $series) use ($attributes): void {
        $series->getConnection()->table($series->getTable())->insert($attributes + ['id' => (string) Str::uuid()]);
    });

    $action = app(SaveEventSeriesAction::class);

    try {
        expect(fn () => $action->handle(new EventSeries, $attributes))->toThrow(ValidationException::class)
            ->and(EventSeries::query()->where('slug', $slug)->exists())->toBeFalse();
    } finally {
        EventFacade::forget($eventName);
    }

    expect($action->handle(new EventSeries, $attributes)->slug)->toBe($slug)
        ->and(EventSeries::query()->where('slug', $slug)->count())->toBe(1);
});

it('propagates non-slug unique violations and non-duplicate query errors when saving an event series', function (): void {
    config()->set('events.owner.enabled', false);
    $action = app(SaveEventSeriesAction::class);
    $eventName = 'eloquent.creating: ' . EventSeries::class;

    EventFacade::listen($eventName, static function (EventSeries $series): void {
        $previous = new PDOException('ERROR: duplicate key value violates unique constraint "event_series_other_unique"', 23505);
        $previous->errorInfo = ['23505', 7, 'ERROR: duplicate key value violates unique constraint "event_series_other_unique"'];

        throw new UniqueConstraintViolationException(
            $series->getConnectionName() ?? 'testing',
            'insert into event_series',
            [],
            $previous,
        );
    });

    try {
        expect(fn () => $action->handle(new EventSeries, [
            'title' => 'Other unique failure',
            'slug' => 'other-unique-' . Str::random(12),
            'series_type' => 'recurring',
            'visibility' => 'public',
            'status' => 'active',
        ]))->toThrow(UniqueConstraintViolationException::class);
    } finally {
        EventFacade::forget($eventName);
    }

    EventFacade::listen($eventName, static function (EventSeries $series): void {
        throw new QueryException(
            $series->getConnectionName() ?? 'testing',
            'insert into event_series',
            [],
            new PDOException('not null violation', 23502),
        );
    });

    try {
        expect(fn () => $action->handle(new EventSeries, [
            'title' => 'Generic query failure',
            'slug' => 'generic-query-' . Str::random(12),
            'series_type' => 'recurring',
            'visibility' => 'public',
            'status' => 'active',
        ]))->toThrow(QueryException::class);
    } finally {
        EventFacade::forget($eventName);
    }
});
