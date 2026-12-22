<?php

declare(strict_types=1);

use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Signals\SignalsCommerceTestCase;
use AIArmada\Orders\Events\OrderRefundRecorded;
use AIArmada\Orders\Models\Order;
use AIArmada\Signals\Features\Ingestion\Actions\ProcessSignalInbox;
use AIArmada\Signals\Features\Ingestion\Actions\Recorders\CheckoutSignalRecorder;
use AIArmada\Signals\Features\Ingestion\Actions\Recorders\OrderSignalRecorder;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

uses(SignalsCommerceTestCase::class);

function lifecycleTestProperty(): TrackedProperty
{
    return TrackedProperty::query()->create([
        'name' => 'Lifecycle Property',
        'slug' => 'lifecycle-property-' . Str::lower(Str::random(6)),
        'type' => 'website',
        'currency' => 'MYR',
        'timezone' => 'UTC',
        'is_active' => true,
    ]);
}

function lifecycleTestSession(User $owner): CheckoutSession
{
    $session = CheckoutSession::query()->create([
        'cart_id' => 'lifecycle-cart-' . Str::lower(Str::random(6)),
        'customer_id' => $owner->id,
        'status' => 'pending',
    ]);
    $session->forceFill([
        'grand_total' => 10000,
        'currency' => 'MYR',
        'completed_at' => Carbon::now(),
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => $owner->getKey(),
    ])->save();

    return $session;
}

function lifecycleTestOrder(User $owner): Order
{
    $order = Order::query()->create([
        'order_number' => 'LC-' . Str::upper(Str::random(8)),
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

/** @param array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|null $receipt */
function lifecycleMaterializedEvent(?array $receipt): ?SignalEvent
{
    if ($receipt === null || $receipt['receipt_id'] === null) {
        return null;
    }

    $row = SignalInbox::query()->withoutOwnerScope()->find($receipt['receipt_id']);

    return $row !== null && $row->event_id !== null
        ? SignalEvent::query()->withoutOwnerScope()->find($row->event_id)
        : null;
}

it('deduplicates both checkout lifecycle events without collapsing started and completed', function (): void {
    $owner = User::query()->firstOrFail();
    lifecycleTestProperty();
    $session = lifecycleTestSession($owner);
    $recorder = app(CheckoutSignalRecorder::class);

    $first = $recorder->recordStarted($session);
    $second = $recorder->recordStarted($session);

    expect($first)->not->toBeNull()
        ->and($second['receipt_id'])->toBe($first['receipt_id'])
        ->and(SignalInbox::query()->withoutOwnerScope()->count())->toBe(1);

    app(ProcessSignalInbox::class)->run();

    expect(SignalEvent::query()->withoutOwnerScope()->count())->toBe(1);

    $completed = $recorder->recordCompleted($session);
    $completedRetry = $recorder->recordCompleted($session);

    app(ProcessSignalInbox::class)->run();

    expect($completed['receipt_id'])->not->toBe($first['receipt_id'])
        ->and($completedRetry['receipt_id'])->toBe($completed['receipt_id'])
        ->and(lifecycleMaterializedEvent($completed)?->event_name)->toBe('checkout.completed')
        ->and(SignalEvent::query()->withoutOwnerScope()->count())->toBe(2);
});

it('deduplicates order paid retries per gateway transaction without collapsing distinct payments', function (): void {
    $owner = User::query()->firstOrFail();
    lifecycleTestProperty();
    $order = lifecycleTestOrder($owner);

    $recorder = app(OrderSignalRecorder::class);
    $first = $recorder->recordPaid($order, 'txn-lifecycle-1', 'chip', 4000, now()->toIso8601String());
    $retry = $recorder->recordPaid($order, 'txn-lifecycle-1', 'chip', 4000, now()->toIso8601String());

    expect($first)->not->toBeNull()
        ->and($retry['receipt_id'])->toBe($first['receipt_id']);

    app(ProcessSignalInbox::class)->run();

    expect(lifecycleMaterializedEvent($first)?->revenue_minor)->toBe(4000);

    $order->forceFill(['updated_at' => Carbon::now()->addMinute()])->save();
    $retryAfterUpdate = $recorder->recordPaid($order->refresh(), 'txn-lifecycle-1', 'chip', 4000, now()->toIso8601String());

    expect($retryAfterUpdate['receipt_id'])->toBe($first['receipt_id']);

    $sameTxnOtherGateway = $recorder->recordPaid($order->refresh(), 'txn-lifecycle-1', 'stripe', 4000, now()->toIso8601String());
    $secondPayment = $recorder->recordPaid($order->refresh(), 'txn-lifecycle-2', 'chip', 6000, now()->toIso8601String());

    app(ProcessSignalInbox::class)->run();

    expect($sameTxnOtherGateway['receipt_id'])->not->toBe($first['receipt_id'])
        ->and($secondPayment['receipt_id'])->not->toBe($first['receipt_id'])
        ->and($secondPayment['receipt_id'])->not->toBe($sameTxnOtherGateway['receipt_id'])
        ->and(SignalEvent::query()->withoutOwnerScope()->count())->toBe(3);
});

it('deduplicates refunded event retries by stable refund id through the real listener', function (): void {
    $owner = User::query()->firstOrFail();
    lifecycleTestProperty();
    $order = lifecycleTestOrder($owner);
    $frozen = Carbon::now();
    Carbon::setTestNow($frozen);
    $order->forceFill(['updated_at' => $frozen])->save();
    $order->refresh();

    Event::dispatch(new OrderRefundRecorded($order, 4000, 'partial return', 'refund-lifecycle-1', now()->toIso8601String()));
    Event::dispatch(new OrderRefundRecorded($order, 4000, 'partial return', 'refund-lifecycle-1', now()->toIso8601String()));

    app(ProcessSignalInbox::class)->run();

    expect(SignalEvent::query()->withoutOwnerScope()->count())->toBe(1);

    $order->forceFill(['updated_at' => $frozen->copy()->addMinute()])->save();
    Event::dispatch(new OrderRefundRecorded($order->refresh(), 4000, 'partial return', 'refund-lifecycle-1', now()->toIso8601String()));

    expect(SignalEvent::query()->withoutOwnerScope()->count())->toBe(1);

    $order->forceFill(['updated_at' => $frozen])->save();
    Event::dispatch(new OrderRefundRecorded($order->refresh(), 4000, 'partial return', 'refund-lifecycle-2', now()->toIso8601String()));

    app(ProcessSignalInbox::class)->run();

    $events = SignalEvent::query()->withoutOwnerScope()->orderBy('created_at')->get();

    expect($events)->toHaveCount(2)
        ->and($events[0]->idempotency_key)->toStartWith('order-refunded:')
        ->and($events[1]->idempotency_key)->toStartWith('order-refunded:')
        ->and(mb_strlen((string) $events[0]->idempotency_key))->toBeLessThanOrEqual(255)
        ->and(mb_strlen((string) $events[1]->idempotency_key))->toBeLessThanOrEqual(255)
        ->and($events[0]->idempotency_key)->not->toContain('refund-lifecycle-1')
        ->and($events[0]->source_event_id)->toBe('refund-lifecycle-1')
        ->and($events[1]->source_event_id)->toBe('refund-lifecycle-2')
        ->and($events[1]->properties['refund_id'] ?? null)->toBe('refund-lifecycle-2');

    Carbon::setTestNow();
});

it('bounds paid idempotency keys for max-length gateway and transaction ids', function (): void {
    $owner = User::query()->firstOrFail();
    lifecycleTestProperty();
    $order = lifecycleTestOrder($owner);

    $gateway = str_repeat('g', 50);
    $transactionId = str_repeat('t', 255);

    $recorder = app(OrderSignalRecorder::class);
    $first = $recorder->recordPaid($order, $transactionId, $gateway, 4000, now()->toIso8601String());
    $retry = $recorder->recordPaid($order->refresh(), $transactionId, $gateway, 4000, now()->toIso8601String());

    app(ProcessSignalInbox::class)->run();

    $materialized = lifecycleMaterializedEvent($first);

    expect($first)->not->toBeNull()
        ->and(mb_strlen((string) $materialized?->idempotency_key))->toBeLessThanOrEqual(255)
        ->and($materialized?->idempotency_key)->toStartWith('order-paid:')
        ->and($materialized?->source_event_id)->toBe($transactionId)
        ->and($materialized?->properties['transaction_id'] ?? null)->toBe($transactionId)
        ->and($materialized?->properties['gateway'] ?? null)->toBe($gateway)
        ->and($retry['receipt_id'])->toBe($first['receipt_id'])
        ->and(SignalEvent::query()->withoutOwnerScope()->count())->toBe(1);
});

it('keeps delimiter-containing paid tuples distinct without collapsing retries', function (): void {
    $owner = User::query()->firstOrFail();
    lifecycleTestProperty();
    $order = lifecycleTestOrder($owner);

    $recorder = app(OrderSignalRecorder::class);
    $first = $recorder->recordPaid($order, 'c', 'a:b', 1000, now()->toIso8601String());
    $second = $recorder->recordPaid($order->refresh(), 'b:c', 'a', 1000, now()->toIso8601String());
    $retry = $recorder->recordPaid($order->refresh(), 'c', 'a:b', 1000, now()->toIso8601String());

    app(ProcessSignalInbox::class)->run();

    expect($first['receipt_id'])->not->toBe($second['receipt_id'])
        ->and(lifecycleMaterializedEvent($first)?->idempotency_key)->not->toBe(lifecycleMaterializedEvent($second)?->idempotency_key)
        ->and($retry['receipt_id'])->toBe($first['receipt_id'])
        ->and(SignalEvent::query()->withoutOwnerScope()->count())->toBe(2);
});

it('preserves canonical sha256 idempotency keys and throws on invalid utf8 for paid and refunded signals', function (): void {
    $owner = User::query()->firstOrFail();
    lifecycleTestProperty();
    $order = lifecycleTestOrder($owner);
    $orderKey = (string) $order->getKey();
    $occurredAt = now()->toIso8601String();
    $recorder = app(OrderSignalRecorder::class);

    $paid = $recorder->recordPaid($order, 'txn/café-1', 'chip/my', 4000, $occurredAt);
    $refunded = $recorder->recordRefunded($order, 'ref/café-1', 1500, $occurredAt);

    app(ProcessSignalInbox::class)->run();

    $expectedPaidKey = 'order-paid:' . hash('sha256', json_encode(
        ['order' => $orderKey, 'gateway' => 'chip/my', 'transaction' => 'txn/café-1'],
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
    ));
    $expectedRefundedKey = 'order-refunded:' . hash('sha256', json_encode(
        ['order' => $orderKey, 'refund' => 'ref/café-1'],
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
    ));

    expect(lifecycleMaterializedEvent($paid)?->idempotency_key)->toBe($expectedPaidKey)
        ->and(lifecycleMaterializedEvent($refunded)?->idempotency_key)->toBe($expectedRefundedKey);

    $inboxCountBeforeInvalid = SignalInbox::query()->withoutOwnerScope()->count();

    expect(fn () => $recorder->recordPaid($order, "\xB1\x31", 'chip', 4000, $occurredAt))
        ->toThrow(JsonException::class)
        ->and(fn () => $recorder->recordPaid($order, 'txn-ok', "\xB1\x31", 4000, $occurredAt))
        ->toThrow(JsonException::class)
        ->and(fn () => $recorder->recordRefunded($order, "\xB1\x31", 1500, $occurredAt))
        ->toThrow(JsonException::class)
        ->and(SignalInbox::query()->withoutOwnerScope()->count())->toBe($inboxCountBeforeInvalid);
});
