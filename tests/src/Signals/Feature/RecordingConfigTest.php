<?php

declare(strict_types=1);

use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Signals\SignalsCommerceTestCase;
use AIArmada\Orders\Models\Order;
use AIArmada\Signals\Features\Ingestion\Actions\ProcessSignalInbox;
use AIArmada\Signals\Features\Ingestion\Actions\Recorders\CheckoutSignalRecorder;
use AIArmada\Signals\Features\Ingestion\Actions\Recorders\OrderSignalRecorder;
use AIArmada\Signals\Features\Ingestion\Actions\Recorders\SignalRecorderSupport;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

uses(SignalsCommerceTestCase::class);

function recordingTestProperty(): TrackedProperty
{
    return TrackedProperty::query()->create([
        'name' => 'Recording Property',
        'slug' => 'recording-property-' . Str::lower(Str::random(6)),
        'type' => 'website',
        'currency' => 'MYR',
        'timezone' => 'UTC',
        'is_active' => true,
    ]);
}

function recordingTestSession(User $owner): CheckoutSession
{
    $session = CheckoutSession::query()->create([
        'cart_id' => 'recording-cart-' . Str::lower(Str::random(6)),
        'customer_id' => $owner->id,
        'status' => 'pending',
    ]);
    $session->forceFill([
        'grand_total' => 10000,
        'currency' => 'MYR',
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => $owner->getKey(),
    ])->save();

    return $session;
}

function recordingTestOrder(User $owner): Order
{
    $order = Order::query()->create([
        'order_number' => 'RC-' . Str::upper(Str::random(8)),
        'customer_id' => $owner->id,
        'customer_type' => $owner->getMorphClass(),
        'grand_total' => 10000,
        'currency' => 'MYR',
        'paid_at' => Carbon::now(),
    ]);
    $order->forceFill([
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => $owner->getKey(),
    ])->save();

    return $order;
}

it('honors literal dotted event names in the recording config', function (): void {
    config()->set('signals.recording.events', ['order.paid' => false]);

    expect(app(SignalRecorderSupport::class)->isEventRecordingEnabled('order.paid'))->toBeFalse()
        ->and(app(SignalRecorderSupport::class)->isEventRecordingEnabled('order.refunded'))->toBeTrue();
});

it('suppresses recorder output when the literal event is disabled', function (): void {
    $owner = User::query()->firstOrFail();
    recordingTestProperty();
    $session = recordingTestSession($owner);

    config()->set('signals.recording.events', ['checkout.started' => false]);

    expect(app(CheckoutSignalRecorder::class)->recordStarted($session))->toBeNull();

    config()->set('signals.recording.events', ['checkout.started' => true]);

    expect(app(CheckoutSignalRecorder::class)->recordStarted($session))->not->toBeNull();
});

it('selects the refund recording key from the transition, not the emitted name', function (): void {
    $owner = User::query()->firstOrFail();
    recordingTestProperty();
    $order = recordingTestOrder($owner);

    config()->set('signals.integrations.orders.refund_event_name', 'custom.refund.emitted');
    config()->set('signals.recording.events', ['order.refunded' => false]);

    expect(app(OrderSignalRecorder::class)->recordRefunded($order, 'refund-config-1', 1000, now()->toIso8601String(), 'reason'))->toBeNull();

    config()->set('signals.recording.events', ['custom.refund.emitted' => false]);

    $receipt = app(OrderSignalRecorder::class)->recordRefunded($order, 'refund-config-1', 1000, now()->toIso8601String(), 'reason');

    expect($receipt)->not->toBeNull();

    app(ProcessSignalInbox::class)->run();

    expect(SignalEvent::query()->withoutOwnerScope()->sole()->event_name)->toBe('custom.refund.emitted');
});

it('suppresses disabled order recordings before mandatory source reads without a property', function (): void {
    config()->set('signals.recording.events', ['order.paid' => false, 'order.refunded' => false]);

    $order = new Order;
    $order->setRawAttributes([
        'id' => (string) Str::uuid(),
        'order_number' => 'SUPPRESSED-1',
        'currency' => 'MYR',
    ]);

    expect(app(OrderSignalRecorder::class)->recordPaid($order, 'txn-suppressed-1', 'chip', 1000, now()->toIso8601String()))->toBeNull()
        ->and(app(OrderSignalRecorder::class)->recordRefunded($order, 'refund-suppressed-1', 1000, now()->toIso8601String()))->toBeNull();
});

it('requires the authoritative checkout occurrence timestamps instead of an update timestamp', function (): void {
    $owner = User::query()->firstOrFail();
    $property = recordingTestProperty();
    $session = recordingTestSession($owner);
    $recorder = app(CheckoutSignalRecorder::class);

    expect(fn () => $recorder->recordCompleted($session))->toThrow(InvalidArgumentException::class)
        ->and($property->events()->count())->toBe(0);

    $completedAt = Carbon::now()->subMinute();
    $session->forceFill(['completed_at' => $completedAt])->save();

    $recorder->recordStarted($session);
    $recorder->recordCompleted($session);

    app(ProcessSignalInbox::class)->run();

    expect($property->events()->where('event_name', 'checkout.started')->sole()->occurred_at->getTimestamp())->toBe($session->created_at->getTimestamp())
        ->and($property->events()->where('event_name', 'checkout.completed')->sole()->occurred_at->getTimestamp())->toBe($completedAt->getTimestamp());
});
