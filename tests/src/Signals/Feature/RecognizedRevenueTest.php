<?php

declare(strict_types=1);

use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Signals\SignalsCommerceTestCase;
use AIArmada\Orders\Models\Order;
use AIArmada\Signals\Features\Ingestion\Actions\ProcessSignalInbox;
use AIArmada\Signals\Features\Ingestion\Actions\Recorders\CheckoutSignalRecorder;
use AIArmada\Signals\Features\Ingestion\Actions\Recorders\FilamentCartSignalRecorder;
use AIArmada\Signals\Features\Ingestion\Actions\Recorders\OrderSignalRecorder;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Reporting\Actions\AggregateDailyMetrics;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

uses(SignalsCommerceTestCase::class);

function revenueTestProperty(): TrackedProperty
{
    return TrackedProperty::query()->create([
        'name' => 'Revenue Property',
        'slug' => 'revenue-property-' . Str::lower(Str::random(6)),
        'type' => 'website',
        'currency' => 'MYR',
        'timezone' => 'UTC',
        'is_active' => true,
    ]);
}

function revenueTestSession(User $owner, int $grandTotal = 10000): CheckoutSession
{
    $session = CheckoutSession::query()->create([
        'cart_id' => 'revenue-cart-' . Str::lower(Str::random(6)),
        'customer_id' => $owner->id,
        'status' => 'pending',
    ]);
    $session->forceFill([
        'grand_total' => $grandTotal,
        'currency' => 'MYR',
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => $owner->getKey(),
    ])->save();

    return $session;
}

function revenueTestOrder(User $owner, int $grandTotal = 10000): Order
{
    $order = Order::query()->create([
        'order_number' => 'REV-' . Str::upper(Str::random(8)),
        'customer_id' => $owner->id,
        'customer_type' => $owner->getMorphClass(),
        'grand_total' => $grandTotal,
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
function revenueMaterializedEvent(?array $receipt): ?SignalEvent
{
    if ($receipt === null || $receipt['receipt_id'] === null) {
        return null;
    }

    $row = SignalInbox::query()->withoutOwnerScope()->find($receipt['receipt_id']);

    return $row !== null && $row->event_id !== null
        ? SignalEvent::query()->withoutOwnerScope()->find($row->event_id)
        : null;
}

it('does not recognize abandoned checkout value as revenue', function (): void {
    $owner = User::query()->firstOrFail();
    $property = revenueTestProperty();
    $session = revenueTestSession($owner, 10000);

    $receipt = app(CheckoutSignalRecorder::class)->recordStarted($session);

    expect($receipt)->not->toBeNull();

    app(ProcessSignalInbox::class)->run();

    $event = revenueMaterializedEvent($receipt);

    expect($event?->revenue_minor)->toBe(0)
        ->and($event?->properties['total_minor'] ?? null)->toBe(10000);

    $metric = app(AggregateDailyMetrics::class)->aggregateForDate(CarbonImmutable::now(), $property->id);

    expect($metric->revenue_minor)->toBe(0);
});

it('recognizes the paid amount once across started, completed, and paid', function (): void {
    $owner = User::query()->firstOrFail();
    $property = revenueTestProperty();
    $session = revenueTestSession($owner, 24900);
    $session->forceFill(['completed_at' => Carbon::now()])->save();
    $order = revenueTestOrder($owner, 24900);

    $started = app(CheckoutSignalRecorder::class)->recordStarted($session);
    $completed = app(CheckoutSignalRecorder::class)->recordCompleted($session);
    $paid = app(OrderSignalRecorder::class)->recordPaid($order, 'txn-revenue-1', 'chip', 24900, now()->toIso8601String());

    expect($started)->not->toBeNull()
        ->and($completed)->not->toBeNull()
        ->and($paid)->not->toBeNull();

    app(ProcessSignalInbox::class)->run();

    expect(revenueMaterializedEvent($started)?->revenue_minor)->toBe(0)
        ->and(revenueMaterializedEvent($completed)?->revenue_minor)->toBe(0)
        ->and(revenueMaterializedEvent($completed)?->properties['total_minor'] ?? null)->toBe(24900)
        ->and(revenueMaterializedEvent($paid)?->revenue_minor)->toBe(24900)
        ->and(revenueMaterializedEvent($paid)?->properties['order_total_minor'] ?? null)->toBe(24900)
        ->and(revenueMaterializedEvent($paid)?->properties['paid_amount_minor'] ?? null)->toBe(24900);

    $metric = app(AggregateDailyMetrics::class)->aggregateForDate(CarbonImmutable::now(), $property->id);

    expect($metric->revenue_minor)->toBe(24900)
        ->and(SignalEvent::query()->withoutOwnerScope()->where('tracked_property_id', $property->id)->count())->toBe(3);
});

it('totals two partial payments at actual amounts while retries deduplicate', function (): void {
    $owner = User::query()->firstOrFail();
    $property = revenueTestProperty();
    $order = revenueTestOrder($owner, 24900);

    $recorder = app(OrderSignalRecorder::class);
    $first = $recorder->recordPaid($order, 'txn-partial-1', 'chip', 10000, now()->toIso8601String());
    $retry = $recorder->recordPaid($order, 'txn-partial-1', 'chip', 10000, now()->toIso8601String());
    $second = $recorder->recordPaid($order, 'txn-partial-2', 'chip', 14900, now()->toIso8601String());
    $otherGateway = $recorder->recordPaid($order, 'txn-partial-1', 'stripe', 10000, now()->toIso8601String());

    expect($retry['receipt_id'])->toBe($first['receipt_id'])
        ->and($second['receipt_id'])->not->toBe($first['receipt_id'])
        ->and($otherGateway['receipt_id'])->not->toBe($first['receipt_id']);

    app(ProcessSignalInbox::class)->run();

    expect(revenueMaterializedEvent($first)?->revenue_minor)->toBe(10000)
        ->and(revenueMaterializedEvent($second)?->revenue_minor)->toBe(14900);

    $metric = app(AggregateDailyMetrics::class)->aggregateForDate(CarbonImmutable::now(), $property->id);

    expect($metric->revenue_minor)->toBe(34900)
        ->and(SignalEvent::query()->withoutOwnerScope()->where('tracked_property_id', $property->id)->count())->toBe(3);
});

it('records refunds separately from gross revenue and deduplicates retries', function (): void {
    $owner = User::query()->firstOrFail();
    $property = revenueTestProperty();
    $order = revenueTestOrder($owner, 24900);

    app(OrderSignalRecorder::class)->recordPaid($order, 'txn-revenue-2', 'chip', 24900, now()->toIso8601String());
    $refund = app(OrderSignalRecorder::class)->recordRefunded($order, 'refund-revenue-1', 24900, now()->toIso8601String(), 'customer request');

    expect($refund)->not->toBeNull();

    app(ProcessSignalInbox::class)->run();

    $refundEvent = revenueMaterializedEvent($refund);

    expect($refundEvent?->revenue_minor)->toBe(0)
        ->and($refundEvent?->refunded_minor)->toBe(24900)
        ->and($refundEvent?->properties)->not->toHaveKey('refund_amount_minor')
        ->and($refundEvent?->properties['refund_id'] ?? null)->toBe('refund-revenue-1')
        ->and($refundEvent?->properties['order_total_minor'] ?? null)->toBe(24900);

    $metric = app(AggregateDailyMetrics::class)->aggregateForDate(CarbonImmutable::now(), $property->id);

    expect($metric->revenue_minor)->toBe(24900)
        ->and($metric->refunded_minor)->toBe(24900);

    $retry = app(OrderSignalRecorder::class)->recordRefunded($order, 'refund-revenue-1', 24900, now()->toIso8601String(), 'customer request');
    expect($retry['receipt_id'])->toBe($refund['receipt_id']);

    $metric = app(AggregateDailyMetrics::class)->aggregateForDate(CarbonImmutable::now(), $property->id);
    expect($metric->refunded_minor)->toBe(24900);
});

it('keeps cart snapshot values out of recognized revenue', function (): void {
    $owner = User::query()->firstOrFail();
    revenueTestProperty();

    $event = new class($owner->getMorphClass(), (string) $owner->getKey())
    {
        public function __construct(
            public string $ownerType,
            public string $ownerId,
            public string $cartIdentifier = 'high-value-cart',
            public string $cartInstance = 'default',
            public string $sourceEventId = 'cart-evt-1',
            public int $totalMinor = 50000,
            public string $currency = 'MYR',
            public string $occurredAt = '2026-10-04T10:00:00+00:00',
            public int $subtotalMinor = 50000,
            public int $totalQuantity = 2,
            public int $uniqueItemCount = 1,
            public int $itemCount = 1,
        ) {}
    };

    $recorder = app(FilamentCartSignalRecorder::class);
    $recorded = $recorder->record($event, 'cart.high_value.detected');
    $replay = $recorder->record($event, 'cart.high_value.detected');
    $event->sourceEventId = 'cart-evt-2';
    $second = $recorder->record($event, 'cart.high_value.detected');
    config()->set('signals.recording.events', ['cart.high_value.detected' => false]);
    $event->sourceEventId = 'cart-evt-3';

    app(ProcessSignalInbox::class)->run();

    expect($recorded)->not->toBeNull()
        ->and(revenueMaterializedEvent($recorded)?->revenue_minor)->toBe(0)
        ->and(revenueMaterializedEvent($recorded)?->properties['cart_total_minor'] ?? null)->toBe(50000)
        ->and($replay['receipt_id'] ?? null)->toBe($recorded['receipt_id'] ?? null)
        ->and(($second['receipt_id'] ?? null) !== ($recorded['receipt_id'] ?? null))->toBeTrue()
        ->and($recorder->record($event, 'cart.high_value.detected'))->toBeNull()
        ->and(SignalEvent::query()->withoutOwnerScope()->where('event_name', 'cart.high_value.detected')->count())->toBe(2);
});

it('rejects malformed financial occurrence timestamps without recording at the current time', function (): void {
    $owner = User::query()->firstOrFail();
    revenueTestProperty();
    $order = revenueTestOrder($owner);
    $recorder = app(OrderSignalRecorder::class);

    foreach (['', 'tomorrow', '2026-02-30T12:00:00+00:00', '2026-12-01T12:00:00'] as $invalid) {
        expect(fn () => $recorder->recordPaid($order, 'txn-invalid-date', 'chip', 1000, $invalid))
            ->toThrow(InvalidArgumentException::class)
            ->and(fn () => $recorder->recordRefunded($order, 'refund-invalid-date', 1000, $invalid))
            ->toThrow(InvalidArgumentException::class);
    }

    expect(SignalEvent::query()->withoutOwnerScope()->count())->toBe(0);
});
