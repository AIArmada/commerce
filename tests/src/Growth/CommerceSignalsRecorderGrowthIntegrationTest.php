<?php

declare(strict_types=1);

use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Support\EloquentRecordReference;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Growth\Actions\AggregateExperimentMetrics;
use AIArmada\Growth\Models\Assignment;
use AIArmada\Growth\Models\Experiment;
use AIArmada\Growth\Models\Variant;
use AIArmada\Orders\Models\Order;
use AIArmada\Signals\Features\Ingestion\Actions\CommerceSignalsRecorder;
use AIArmada\Signals\Features\Ingestion\Actions\IdentifySignalIdentity;
use AIArmada\Signals\Features\Ingestion\Actions\ProcessSignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

function growthRecorderOwner(): User
{
    return User::query()->create([
        'name' => 'Growth Recorder Owner ' . Str::random(6),
        'email' => 'growth-recorder-' . Str::lower(Str::random(8)) . '@example.com',
        'password' => 'secret',
    ]);
}

function growthRecorderTrackedProperty(User $owner): TrackedProperty
{
    return OwnerContext::withOwner($owner, fn (): TrackedProperty => TrackedProperty::query()->create([
        'name' => 'Growth Recorder Property ' . Str::random(6),
        'slug' => 'growth-recorder-' . Str::lower(Str::random(8)),
        'write_key' => Str::random(40),
        'type' => 'website',
        'timezone' => 'UTC',
        'currency' => 'MYR',
        'is_active' => true,
    ]));
}

function growthRecorderExperimentContext(User $owner, TrackedProperty $trackedProperty, string $customerId, string $cartId): array
{
    return OwnerContext::withOwner($owner, function () use ($cartId, $customerId, $trackedProperty): array {
        /** @var Experiment $experiment */
        $experiment = Experiment::factory()->create([
            'tracked_property_id' => $trackedProperty->getKey(),
            'module_type' => 'pricing_test',
            'status' => 'active',
        ]);

        /** @var Variant $variant */
        $variant = Variant::factory()->create([
            'experiment_id' => $experiment->getKey(),
            'code' => 'B',
            'name' => 'Premium Price',
            'traffic_percentage' => 100,
            'position' => 1,
        ]);

        $identity = app(IdentifySignalIdentity::class)->handle($trackedProperty, [
            'external_id' => $customerId,
            'anonymous_id' => $cartId,
            'email' => 'growth-recorder-customer-' . Str::lower(Str::random(8)) . '@example.com',
        ]);

        $assignment = Assignment::query()->create([
            'experiment_id' => $experiment->getKey(),
            'variant_id' => $variant->getKey(),
            'signal_identity_id' => $identity->getKey(),
            'subject_key' => 'anonymous:' . $cartId,
            'bucket' => 0,
            'assigned_at' => now(),
            'first_exposed_at' => now(),
            'last_seen_at' => now(),
        ]);

        return [$experiment, $variant, $identity, $assignment];
    });
}

it('records checkout and order signals with projected experiment context', function (): void {
    $owner = growthRecorderOwner();
    $trackedProperty = growthRecorderTrackedProperty($owner);
    [$experiment, $variant] = growthRecorderExperimentContext($owner, $trackedProperty, '01920000-0000-7000-8000-000000000802', 'cart-recorder-1');

    $checkoutSession = OwnerContext::withOwner($owner, function () use ($owner): CheckoutSession {
        $session = CheckoutSession::query()->create([
            'cart_id' => 'cart-recorder-1',
            'customer_id' => '01920000-0000-7000-8000-000000000802',
            'grand_total' => 129900,
            'currency' => 'MYR',
            'selected_payment_gateway' => 'chip',
            'selected_shipping_method' => 'express',
        ]);

        $session->forceFill([
            'owner_type' => $owner->getMorphClass(),
            'owner_id' => (string) $owner->getKey(),
        ])->saveQuietly();

        return $session->fresh();
    });

    $order = OwnerContext::withOwner($owner, function () use ($owner, $checkoutSession): Order {
        $order = Order::query()->make([
            'customer_id' => '01920000-0000-7000-8000-000000000802',
            'grand_total' => 129900,
            'currency' => 'MYR',
            'metadata' => [
                'checkout_session_id' => $checkoutSession->getKey(),
                'cart_id' => 'cart-recorder-1',
            ],
            'paid_at' => now(),
        ]);

        $order->assignOwner($owner);
        $order->save();

        return $order;
    });

    $recorder = app(CommerceSignalsRecorder::class);

    [$checkoutStarted, $orderPaid, $orderRefunded] = OwnerContext::withOwner($owner, function () use ($recorder, $checkoutSession, $order): array {
        return [
            $recorder->recordCheckoutStarted($checkoutSession),
            $recorder->recordOrderPaid($order, 'txn-growth-1', 'chip', 129900, now()->toIso8601String()),
            $recorder->recordOrderRefunded($order, 'refund-growth-1', 1500, now()->toIso8601String(), 'customer-request'),
        ];
    });

    expect($checkoutStarted)->not->toBeNull()
        ->and($orderPaid)->not->toBeNull()
        ->and($orderRefunded)->not->toBeNull()
        ->and(SignalInbox::query()->withoutOwnerScope()->where('tracked_property_id', $trackedProperty->id)->count())->toBe(3);

    OwnerContext::withOwner($owner, fn (): array => app(ProcessSignalInbox::class)->run());

    $checkoutStartedEvent = SignalEvent::query()->withoutOwnerScope()->where('event_name', 'checkout.started')->sole();
    $orderPaidEvent = SignalEvent::query()->withoutOwnerScope()->where('event_name', 'order.paid')->sole();
    $orderRefundedEvent = SignalEvent::query()->withoutOwnerScope()->where('event_name', 'order.refunded')->sole();

    expect(data_get($checkoutStartedEvent?->properties, 'experiment_contexts.0.experiment_id'))->toBe((string) $experiment->getKey())
        ->and(data_get($orderPaidEvent?->properties, 'experiment_contexts.0.variant_id'))->toBe((string) $variant->getKey())
        ->and(data_get($orderPaidEvent?->properties, 'cart_id'))->toBe('cart-recorder-1')
        ->and(data_get($orderPaidEvent?->properties, 'checkout_session_id'))->toBe((string) $checkoutSession->getKey())
        ->and(data_get($orderRefundedEvent?->properties, 'refund_reason'))->toBeNull()
        ->and($orderRefundedEvent?->event_name)->toBe('order.refunded')
        ->and($orderRefundedEvent?->revenue_minor)->toBe(0)
        ->and($orderRefundedEvent?->refunded_minor)->toBe(1500);

    $metrics = OwnerContext::withOwner($owner, fn (): array => app(AggregateExperimentMetrics::class)->handle($experiment));

    expect($metrics['totals']['revenue_minor'])->toBe(128400);
});

it('reads cart context from order metadata when strict missing-attribute protection is enabled', function (): void {
    $previous = Model::preventsAccessingMissingAttributes();
    Model::preventAccessingMissingAttributes(true);

    try {
        $owner = growthRecorderOwner();
        $trackedProperty = growthRecorderTrackedProperty($owner);
        [$experiment, $variant] = growthRecorderExperimentContext($owner, $trackedProperty, '01920000-0000-7000-8000-000000000804', 'cart-recorder-strict');

        $order = OwnerContext::withOwner($owner, function () use ($owner): Order {
            $order = Order::query()->make([
                'customer_id' => '01920000-0000-7000-8000-000000000804',
                'grand_total' => 90900,
                'currency' => 'MYR',
                'metadata' => [
                    'checkout_session_id' => 'checkout-session-strict',
                    'cart_id' => 'cart-recorder-strict',
                ],
                'paid_at' => now(),
            ]);

            $order->assignOwner($owner);
            $order->save();

            return $order;
        });

        $receipt = app(CommerceSignalsRecorder::class)->recordOrderPaid($order, 'txn-growth-strict', 'chip', 90900, now()->toIso8601String());

        expect($receipt)->not->toBeNull();

        OwnerContext::withOwner($owner, fn (): array => app(ProcessSignalInbox::class)->run());

        $orderPaid = SignalEvent::query()->withoutOwnerScope()->where('event_name', 'order.paid')->sole();

        expect(data_get($orderPaid?->properties, 'cart_id'))->toBe('cart-recorder-strict')
            ->and(data_get($orderPaid?->properties, 'checkout_session_id'))->toBe('checkout-session-strict')
            ->and(data_get($orderPaid?->properties, 'experiment_contexts.0.experiment_id'))->toBe((string) $experiment->getKey())
            ->and(data_get($orderPaid?->properties, 'experiment_contexts.0.variant_id'))->toBe((string) $variant->getKey());
    } finally {
        Model::preventAccessingMissingAttributes($previous);
    }
});

it('uses the tracked property owner for growth enrichment when only a resolver owner is present', function (): void {
    $owner = growthRecorderOwner();
    $foreignOwner = growthRecorderOwner();
    $trackedProperty = growthRecorderTrackedProperty($owner);
    [$experiment, $variant] = growthRecorderExperimentContext($owner, $trackedProperty, '01920000-0000-7000-8000-000000000803', 'cart-recorder-2');

    $order = OwnerContext::withOwner($owner, function () use ($owner): Order {
        $order = Order::query()->make([
            'customer_id' => '01920000-0000-7000-8000-000000000803',
            'grand_total' => 219900,
            'currency' => 'MYR',
            'metadata' => [
                'cart_id' => 'cart-recorder-2',
            ],
            'paid_at' => now(),
        ]);

        $order->assignOwner($owner);
        $order->save();

        return $order;
    });

    app()->bind(OwnerResolverInterface::class, fn (): OwnerResolverInterface => new class($foreignOwner) implements OwnerResolverInterface
    {
        public function __construct(
            private readonly User $owner,
        ) {}

        public function resolve(): ?RecordReference
        {
            return EloquentRecordReference::fromModel($this->owner);
        }
    });

    $recorder = app(CommerceSignalsRecorder::class);
    $receipt = $recorder->recordOrderPaid($order, 'txn-growth-2', 'chip', 219900, now()->toIso8601String());

    expect($receipt)->not->toBeNull();

    OwnerContext::withOwner($owner, fn (): array => app(ProcessSignalInbox::class)->run());

    $orderPaid = SignalEvent::query()->withoutOwnerScope()->where('event_name', 'order.paid')->sole();

    expect(data_get($orderPaid?->properties, 'experiment_contexts.0.experiment_id'))->toBe((string) $experiment->getKey())
        ->and(data_get($orderPaid?->properties, 'experiment_contexts.0.variant_id'))->toBe((string) $variant->getKey())
        ->and(data_get($orderPaid?->properties, 'order_id'))->toBe((string) $order->getKey());
});

it('throws when a trusted checkout source is missing its required revenue field', function (): void {
    $owner = growthRecorderOwner();
    growthRecorderTrackedProperty($owner);

    $checkoutSession = new CheckoutSession;
    $checkoutSession->setRawAttributes([
        'id' => (string) Str::uuid(),
        'created_at' => CarbonImmutable::now(),
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => (string) $owner->getKey(),
    ]);

    expect(fn (): ?array => app(CommerceSignalsRecorder::class)->recordCheckoutStarted($checkoutSession))
        ->toThrow(InvalidArgumentException::class, 'grand_total');
});

it('honors separate explicit checkout and order property bindings without falling back to a sole property', function (): void {
    $owner = growthRecorderOwner();
    $property = growthRecorderTrackedProperty($owner);
    $attributes = ['id' => (string) Str::uuid7(), 'owner_type' => $owner->getMorphClass(), 'owner_id' => (string) $owner->getKey(), 'grand_total' => 1000, 'currency' => 'MYR', 'created_at' => CarbonImmutable::now(), 'paid_at' => CarbonImmutable::now()];
    $session = (new CheckoutSession)->setRawAttributes($attributes);
    $order = (new Order)->setRawAttributes($attributes);
    $recorder = app(CommerceSignalsRecorder::class);
    config()->set('signals.integrations.checkout.tracked_property.id', (string) Str::uuid7());
    config()->set('signals.integrations.orders.tracked_property.id', (string) Str::uuid7());

    expect($recorder->recordCheckoutStarted($session))->toBeNull()
        ->and($recorder->recordOrderPaid($order, 'configured-order', 'chip', 1000, now()->toIso8601String()))->toBeNull()
        ->and($property->events()->count())->toBe(0);

    $other = growthRecorderTrackedProperty($owner);
    config()->set('signals.integrations.checkout.tracked_property.id', $property->id);
    config()->set('signals.integrations.orders.tracked_property.id', $other->id);

    expect($recorder->recordCheckoutStarted($session))->not->toBeNull()
        ->and($recorder->recordOrderPaid($order, 'configured-order', 'chip', 1000, now()->toIso8601String()))->not->toBeNull();

    OwnerContext::withOwner($owner, fn (): array => app(ProcessSignalInbox::class)->run());

    expect(SignalEvent::query()->withoutOwnerScope()->where('event_name', 'checkout.started')->sole()->tracked_property_id)->toBe($property->id)
        ->and(SignalEvent::query()->withoutOwnerScope()->where('event_name', 'order.paid')->sole()->tracked_property_id)->toBe($other->id);
});
