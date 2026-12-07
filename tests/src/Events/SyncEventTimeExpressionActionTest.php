<?php

declare(strict_types=1);

use AIArmada\Events\Data\EventTimeExpressionWrite;
use AIArmada\Events\Features\Catalog\Actions\SyncEventTimeExpressionAction;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Catalog\Models\EventTimeExpression;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event as EventFacade;

it('synchronizes exact event and occurrence expression scopes without losing provenance', function (): void {
    config()->set('events.owner.enabled', false);
    $event = Event::factory()->create();
    $occurrence = EventOccurrence::factory()->create(['event_id' => $event->id]);
    $action = app(SyncEventTimeExpressionAction::class);
    $data = new EventTimeExpressionWrite('relative', 'opening', 'after', 5, 'Opening', null, CarbonImmutable::parse('2026-12-07T00:00:00Z'), ['source' => 'initial']);
    $eventId = $action->handle($event, 'custom', $data);
    $occurrenceId = $action->handle($occurrence, 'custom', $data);

    expect($occurrenceId)->not->toBe($eventId)
        ->and($action->handle($event, 'custom', new EventTimeExpressionWrite('relative', 'closing', 'before', 10, null, null, null, ['other' => true])))->toBe($eventId);

    $row = EventTimeExpression::query()->findOrFail($eventId);

    expect($row->anchor_code)->toBe('closing')
        ->and($row->metadata)->toEqual(['source' => 'initial', 'other' => true])
        ->and($row->resolved_starts_at?->timestamp)->toBe($data->resolvedStartsAt->getTimestamp());

    $action->handle($event, 'custom', null);

    expect(EventTimeExpression::query()->whereKey($eventId)->exists())->toBeFalse()
        ->and(EventTimeExpression::query()->whereKey($occurrenceId)->exists())->toBeTrue();
});

it('rolls back an expression write when a model event vetoes persistence', function (): void {
    config()->set('events.owner.enabled', false);
    $event = Event::factory()->create();
    EventFacade::listen('eloquent.saving: ' . EventTimeExpression::class, static fn (): bool => false);

    try {
        expect(fn () => app(SyncEventTimeExpressionAction::class)->handle($event, 'custom', new EventTimeExpressionWrite('relative', null, null, null, null, null, null)))
            ->toThrow(RuntimeException::class, 'persistence was cancelled');

        expect(EventTimeExpression::query()->where('event_id', $event->id)->exists())->toBeFalse();
    } finally {
        EventFacade::forget('eloquent.saving: ' . EventTimeExpression::class);
    }
});

it('rejects an unpersisted time-expression scope before touching a persisted event', function (): void {
    config()->set('events.owner.enabled', false);
    $event = Event::factory()->create();
    $unpersisted = new Event;
    $unpersisted->id = $event->id;

    expect(fn () => app(SyncEventTimeExpressionAction::class)->handle($unpersisted, 'custom', null))
        ->toThrow(InvalidArgumentException::class, 'A persisted configured event scope is required.')
        ->and(EventTimeExpression::query()->where('event_id', $event->id)->exists())->toBeFalse();
});
