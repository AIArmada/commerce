<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\Communications\Events\DeliveryDelivered;
use AIArmada\Feedback\Events\FeedbackResponseSubmitted;
use AIArmada\Signals\Features\Ingestion\Actions\CommerceSignalsRecorder;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Support\CommerceSignalsIntegrationRegistrar;
use AIArmada\Signals\Features\Ingestion\Support\SignalEventMap;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(SignalsTestCase::class);

it('registers opt-in lifecycle events and records stable nonmonetary observations in the host transaction', function (): void {
    $owner = User::query()->firstOrFail();
    $property = TrackedProperty::query()->create(['name' => 'Lifecycle', 'slug' => 'lifecycle']);
    $event = new FeedbackResponseSubmitted((string) Str::uuid7(), (string) Str::uuid7(), $owner->getMorphClass(), (string) $owner->getKey());
    $recorder = app(CommerceSignalsRecorder::class);

    expect($recorder->recordDomainLifecycle($event))->toBeNull();
    config()->set('signals.integrations.feedback.enabled', true);
    config()->set('signals.integrations.communications.enabled', true);
    app(CommerceSignalsIntegrationRegistrar::class)->boot();

    event($event);
    event($event);
    $row = $property->events()->where('event_name', 'feedback.response.submitted')->sole();
    expect($row->source_event_id)->toBe(hash('sha256', $event->responseId))
        ->and($row->revenue_minor)->toBe(0)
        ->and($row->properties)->toBeNull();

    $delivery = new DeliveryDelivered((string) Str::uuid7(), (string) Str::uuid7(), $owner->getMorphClass(), (string) $owner->getKey());
    expect(fn () => DB::transaction(function () use ($delivery): void {
        event($delivery);

        throw new RuntimeException('host rollback');
    }))->toThrow(RuntimeException::class, 'host rollback');
    expect($property->events()->where('event_name', 'communication.delivery.delivered')->count())->toBe(0);
    event($delivery);
    expect($property->events()->where('event_name', 'communication.delivery.delivered')->count())->toBe(1);
});

it('maps each registered lifecycle source to a distinct trusted event definition', function (): void {
    $definitions = config('signals.ingestion.event_definitions');
    $names = [];

    foreach (SignalEventMap::lifecycle() as $class => $definition) {
        expect(class_exists($class))->toBeTrue()
            ->and(SignalEventMap::for($class)['method'])->toBe('recordDomainLifecycle')
            ->and($definitions[$definition['name']]['producer'])->toBe($definition['integration'])
            ->and($definitions[$definition['name']]['sources'])->toBe(['trusted']);
        $names[] = $definition['name'];
    }

    expect(array_unique($names))->toHaveCount(count($names));
});

it('never redirects a configured lifecycle source to a different tracked property', function (): void {
    $owner = User::query()->firstOrFail();
    $property = TrackedProperty::query()->create(['name' => 'Allowed property', 'slug' => 'allowed-property']);
    $event = new FeedbackResponseSubmitted((string) Str::uuid7(), (string) Str::uuid7(), $owner->getMorphClass(), (string) $owner->getKey());
    $recorder = app(CommerceSignalsRecorder::class);
    config()->set('signals.integrations.feedback.enabled', true);
    config()->set('signals.integrations.feedback.tracked_property.id', (string) Str::uuid7());

    expect($recorder->recordDomainLifecycle($event))->toBeNull()
        ->and($property->events()->count())->toBe(0);

    config()->set('signals.integrations.feedback.tracked_property.id', $property->id);

    expect($recorder->recordDomainLifecycle($event))->not->toBeNull()
        ->and($property->events()->count())->toBe(1);
});
