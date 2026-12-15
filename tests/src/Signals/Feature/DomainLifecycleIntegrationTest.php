<?php

declare(strict_types=1);

use AIArmada\Cashier\Contracts\PaymentContract;
use AIArmada\Cashier\Events\PaymentFailed;
use AIArmada\Cashier\Events\PaymentSucceeded;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\Communications\Events\DeliveryDelivered;
use AIArmada\Customers\Events\CustomerCreated;
use AIArmada\Customers\Models\Customer;
use AIArmada\Engagement\Events\BookmarkCreated;
use AIArmada\Events\Events\EventRegistrationCreated;
use AIArmada\Feedback\Events\FeedbackResponseSubmitted;
use AIArmada\Growth\Events\ExperimentCreated;
use AIArmada\Inventory\Features\Stock\Events\InventoryReceived;
use AIArmada\Inventory\Features\Stock\Models\InventoryLevel;
use AIArmada\Inventory\Features\Stock\Models\InventoryMovement;
use AIArmada\Membership\Events\MembershipApplicationApproved;
use AIArmada\Membership\Models\MembershipApplication;
use AIArmada\Products\Events\ProductCreated;
use AIArmada\Products\Models\Product;
use AIArmada\Promotions\Events\PromotionCreated;
use AIArmada\Promotions\Models\Promotion;
use AIArmada\Referrals\Events\ReferralQualified;
use AIArmada\Referrals\Models\ReferralInvite;
use AIArmada\Referrals\Models\ReferralProgram;
use AIArmada\Rewards\Events\RewardProgramVersionPublished;
use AIArmada\Shipping\Features\Shipments\Events\ShipmentDelivered;
use AIArmada\Shipping\Features\Shipments\Models\Shipment;
use AIArmada\Signals\Features\Ingestion\Actions\CommerceSignalsRecorder;
use AIArmada\Signals\Features\Ingestion\Actions\ProcessSignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Support\CommerceSignalsIntegrationRegistrar;
use AIArmada\Signals\Features\Ingestion\Support\SignalEventMap;
use AIArmada\Ticketing\Data\PassData;
use AIArmada\Ticketing\Events\PassIssued;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(SignalsTestCase::class);

it('registers opt-in lifecycle events and records stable nonmonetary observations in the host transaction', function (): void {
    $owner = User::query()->firstOrFail();
    $property = TrackedProperty::query()->create(['name' => 'Lifecycle', 'slug' => 'lifecycle']);
    $event = new FeedbackResponseSubmitted((string) Str::uuid7(), (string) Str::uuid7(), $owner->getMorphClass(), (string) $owner->getKey(), CarbonImmutable::now()->subMinute());
    $recorder = app(CommerceSignalsRecorder::class);

    expect($recorder->recordDomainLifecycle($event))->toBeNull();
    config()->set('signals.integrations.feedback.enabled', true);
    config()->set('signals.integrations.communications.enabled', true);
    app(CommerceSignalsIntegrationRegistrar::class)->boot();

    event($event);
    event($event);

    app(ProcessSignalInbox::class)->run();

    $row = $property->events()->where('event_name', 'feedback.response.submitted')->sole();
    expect($row->source_event_id)->toBe(hash('sha256', $event->responseId))
        ->and($row->occurred_at->getTimestamp())->toBe($event->occurredAt->getTimestamp())
        ->and($row->revenue_minor)->toBe(0)
        ->and($row->properties)->toBeNull();

    $delivery = new DeliveryDelivered((string) Str::uuid7(), (string) Str::uuid7(), $owner->getMorphClass(), (string) $owner->getKey(), CarbonImmutable::now()->subMinute());
    expect(fn () => DB::transaction(function () use ($delivery): void {
        event($delivery);

        throw new RuntimeException('host rollback');
    }))->toThrow(RuntimeException::class, 'host rollback');
    expect($property->events()->where('event_name', 'communication.delivery.delivered')->count())->toBe(0);
    event($delivery);

    app(ProcessSignalInbox::class)->run();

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
    $event = new FeedbackResponseSubmitted((string) Str::uuid7(), (string) Str::uuid7(), $owner->getMorphClass(), (string) $owner->getKey(), CarbonImmutable::now()->subMinute());
    $recorder = app(CommerceSignalsRecorder::class);
    config()->set('signals.integrations.feedback.enabled', true);
    foreach ([(string) Str::uuid7(), 'not-a-uuid', '', 123, []] as $invalidId) {
        config()->set('signals.integrations.feedback.tracked_property.id', $invalidId);

        expect($recorder->recordDomainLifecycle($event))->toBeNull()
            ->and($property->events()->count())->toBe(0);
    }

    config()->set('signals.integrations.feedback.tracked_property.id', $property->id);

    expect($recorder->recordDomainLifecycle($event))->not->toBeNull();

    app(ProcessSignalInbox::class)->run();

    expect($property->events()->count())->toBe(1);
});

/** @param array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|null $receipt */
function domainLifecycleMaterializedEvent(?array $receipt): ?SignalEvent
{
    if ($receipt === null || $receipt['receipt_id'] === null) {
        return null;
    }

    $row = SignalInbox::query()->withoutOwnerScope()->find($receipt['receipt_id']);

    return $row !== null && $row->event_id !== null
        ? SignalEvent::query()->withoutOwnerScope()->find($row->event_id)
        : null;
}

it('records each canonical lifecycle adapter with owner isolation, stable idempotency and no monetary contribution', function (): void {
    $owner = User::query()->firstOrFail();
    $property = TrackedProperty::query()->create(['name' => 'All lifecycle adapters', 'slug' => 'all-lifecycle-adapters']);
    $ownerType = $owner->getMorphClass();
    $ownerId = (string) $owner->getKey();
    $at = CarbonImmutable::now()->startOfSecond();
    $id = (string) Str::uuid7();
    $attributes = ['id' => $id, 'owner_type' => $ownerType, 'owner_id' => $ownerId];
    $product = (new Product)->setRawAttributes([...$attributes, 'created_at' => $at->toDateTimeString()]);
    $promotion = (new Promotion)->setRawAttributes([...$attributes, 'created_at' => $at->toDateTimeString()]);
    $movement = (new InventoryMovement)->setRawAttributes([...$attributes, 'occurred_at' => $at->toDateTimeString()]);
    $shipment = (new Shipment)->setRawAttributes([...$attributes, 'delivered_at' => $at->toDateTimeString()]);
    $program = (new ReferralProgram)->setRawAttributes($attributes);
    $invite = (new ReferralInvite)->setRawAttributes(['id' => $id, 'qualified_at' => $at->toDateTimeString()])->setRelation('program', $program);
    $payment = Mockery::mock(PaymentContract::class);
    $payment->shouldReceive('id')->andReturn($id);
    $customer = (new Customer)->setRawAttributes([...$attributes, 'created_at' => $at->toDateTimeString()]);
    $application = (new MembershipApplication)->setRawAttributes([...$attributes, 'reviewed_at' => $at->toDateTimeString()]);
    $bookmark = new BookmarkCreated($id, $ownerType, $ownerId, Product::class, $id, $ownerType, $ownerId, $at);
    $sources = [
        [new CustomerCreated($customer), $id],
        [new MembershipApplicationApproved($application), $id],
        [new ProductCreated($product), $id],
        [new PromotionCreated($promotion), $id],
        [new InventoryReceived($product, new InventoryLevel, $movement), $id],
        [new ShipmentDelivered($shipment), $id],
        [new ReferralQualified($invite, []), $id],
        [new DeliveryDelivered($id, $id, $ownerType, $ownerId, $at), $id],
        [$bookmark, $bookmark->occurrenceId],
        [new FeedbackResponseSubmitted($id, $id, $ownerType, $ownerId, $at), $id],
        [new EventRegistrationCreated($id, $id, null, null, $ownerType, $ownerId, $at), $id],
        [new PassIssued(new PassData('test-pass', id: $id), $at, $ownerType, $ownerId), $id],
        [new PaymentSucceeded($payment, 'test-gateway', $product), json_encode(['test-gateway', $id], JSON_THROW_ON_ERROR)],
        [new PaymentFailed($payment, 'test-gateway', $product), json_encode(['test-gateway', $id], JSON_THROW_ON_ERROR)],
        [new RewardProgramVersionPublished($id, $ownerType, $ownerId, $at), $id],
        [new ExperimentCreated($id, $property->id, $ownerType, $ownerId, $at), $id],
    ];
    $recorder = app(CommerceSignalsRecorder::class);
    $definitions = SignalEventMap::lifecycle();
    expect($sources)->toHaveCount(count($definitions));

    foreach ($sources as [$event, $sourceId]) {
        $definition = $definitions[$event::class];
        config()->set('signals.integrations.' . $definition['integration'] . '.enabled', false);
        expect($recorder->recordDomainLifecycle($event))->toBeNull();
        config()->set('signals.integrations.' . $definition['integration'] . '.enabled', true);

        expect(fn () => DB::transaction(function () use ($recorder, $event): void {
            expect($recorder->recordDomainLifecycle($event))->not->toBeNull();

            throw new RuntimeException('rollback lifecycle observation');
        }))->toThrow(RuntimeException::class, 'rollback lifecycle observation');
        expect($property->events()->where('event_name', $definition['name'])->count())->toBe(0);

        $first = $recorder->recordDomainLifecycle($event);
        $second = $recorder->recordDomainLifecycle($event);

        app(ProcessSignalInbox::class)->run();

        $materialized = domainLifecycleMaterializedEvent($first);

        expect($first)->not->toBeNull()
            ->and($second['receipt_id'] ?? null)->toBe($first['receipt_id'] ?? null)
            ->and($materialized?->source_event_id)->toBe(hash('sha256', $sourceId))
            ->and($materialized?->tracked_property_id)->toBe($property->id)
            ->and($materialized?->owner_type)->toBe($ownerType)
            ->and($materialized?->owner_id)->toBe($ownerId)
            ->and($materialized?->ingestion_source)->toBe('trusted')
            ->and($materialized?->revenue_minor)->toBe(0)
            ->and($materialized?->refunded_minor)->toBe(0)
            ->and($materialized?->properties)->toBeNull();
    }

    expect($property->events()->count())->toBe(count($definitions));

    $other = User::query()->create(['name' => 'Other lifecycle owner', 'email' => 'other-lifecycle@example.com', 'password' => 'secret']);
    $foreign = new ExperimentCreated((string) Str::uuid7(), $property->id, $other->getMorphClass(), (string) $other->getKey(), $at);
    expect($recorder->recordDomainLifecycle($foreign))->toBeNull()
        ->and($property->events()->count())->toBe(count($definitions));
});

it('uses one event map for registration and recording while preserving opt-in and per-event switches', function (): void {
    $cartAdded = 'AIArmada\\Cart\\Events\\ItemAdded';
    $networkCreated = 'AIArmada\\AffiliateNetwork\\Events\\OfferCreated';
    $networkUpdated = 'AIArmada\\AffiliateNetwork\\Events\\OfferUpdated';
    $feedback = FeedbackResponseSubmitted::class;

    config()->set('signals.integrations.cart.enabled', true);
    config()->set('signals.integrations.cart.listen_for_item_added', false);
    config()->set('signals.integrations.affiliate_network.enabled', true);
    config()->set('signals.integrations.affiliate_network.listen_for_offer_created', false);
    config()->set('signals.integrations.affiliate_network.listen_for_offer_updated', true);
    config()->set('signals.integrations.feedback.enabled', true);
    $enabled = SignalEventMap::enabledEvents();

    expect($enabled)->not->toContain($cartAdded, $networkCreated)
        ->and($enabled)->toContain($networkUpdated, $feedback)
        ->and(array_unique($enabled))->toBe($enabled);

    foreach ($enabled as $class) {
        expect(SignalEventMap::for($class))->not->toBeNull();
    }
});
