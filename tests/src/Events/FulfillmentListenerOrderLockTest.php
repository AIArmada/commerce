<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Commerce\EntryPoints\Listeners\SyncEventOrderRegistrationsOnFulfillment;
use AIArmada\Events\Features\Registrations\Models\EventRegistration;
use AIArmada\Orders\Events\OrderFulfillmentRequired;
use AIArmada\Orders\Features\Lifecycle\Actions\OrderFlaggedAsFraud;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\States\Canceled;
use AIArmada\Orders\States\Fraud;
use AIArmada\Orders\States\Refunded;
use Illuminate\Support\Facades\DB;

class CrossConnectionEventRegistration extends EventRegistration
{
    protected $connection = 'secondary';
}

function eventFulfillmentLockOrder(): Order
{
    return Order::factory()->paid()->create();
}

function eventFulfillmentLockRegistration(Order $order): EventRegistration
{
    return EventRegistration::factory()->create([
        'event_id' => Event::factory()->create()->getKey(),
        'status' => 'pending',
        'payment_status' => 'paid',
        'external_order_id' => (string) $order->getKey(),
        'external_order_type' => Order::class,
    ]);
}

it('does not confirm registrations when a terminal transition committed first', function (string $status): void {
    $order = eventFulfillmentLockOrder();
    $registration = eventFulfillmentLockRegistration($order);

    DB::table((new Order)->getTable())
        ->where((new Order)->getKeyName(), $order->getKey())
        ->update(['status' => $status]);

    app(SyncEventOrderRegistrationsOnFulfillment::class)->handle(
        new OrderFulfillmentRequired($order, 'txn-terminal', 'stripe')
    );

    expect($registration->fresh()->status->getValue())->toBe('pending')
        ->and($registration->fresh()->payment_status)->toBe('paid');
})->with([
    'canceled' => [Canceled::$name],
    'fraud' => [Fraud::$name],
    'refunded' => [Refunded::$name],
]);

it('does not confirm registrations after a fraud transition commits', function (): void {
    $order = eventFulfillmentLockOrder();
    $registration = eventFulfillmentLockRegistration($order);

    (new OrderFlaggedAsFraud($order->fresh(), 'Fraud review'))->handle();

    app(SyncEventOrderRegistrationsOnFulfillment::class)->handle(
        new OrderFulfillmentRequired($order, 'txn-fraud', 'stripe')
    );

    expect($registration->fresh()->status->getValue())->toBe('pending')
        ->and($registration->fresh()->payment_status)->toBe('paid');
});

it('confirms registrations once when fulfillment wins and replays idempotently', function (): void {
    $order = eventFulfillmentLockOrder();
    $registration = eventFulfillmentLockRegistration($order);
    $listener = app(SyncEventOrderRegistrationsOnFulfillment::class);
    $event = new OrderFulfillmentRequired($order, 'txn-fulfillment', 'stripe');

    $listener->handle($event);
    $listener->handle($event);

    $registration->refresh();

    expect($registration->status->getValue())->toBe('confirmed')
        ->and($registration->payment_status)->toBe('paid')
        ->and(EventRegistration::query()
            ->where('external_order_id', $order->getKey())
            ->where('external_order_type', Order::class)
            ->count())->toBe(1);
});

it('reads the order inside the transaction that writes registrations', function (): void {
    $order = eventFulfillmentLockOrder();
    eventFulfillmentLockRegistration($order);
    $baseline = DB::transactionLevel();
    $transactionLevels = [];

    DB::listen(function ($query) use (&$transactionLevels, $order): void {
        if (str_contains($query->sql, '"' . $order->getTable() . '"')) {
            $transactionLevels[] = DB::transactionLevel();
        }
    });

    app(SyncEventOrderRegistrationsOnFulfillment::class)->handle(
        new OrderFulfillmentRequired($order, 'txn-transaction', 'stripe')
    );

    expect($transactionLevels)->not->toBeEmpty()
        ->and(min($transactionLevels))->toBeGreaterThan($baseline);
});

it('leaves registrations pending when the event owner does not match the persisted order owner', function (): void {
    $order = eventFulfillmentLockOrder();
    $registration = eventFulfillmentLockRegistration($order);
    $otherOwner = User::factory()->create();

    DB::table((new Order)->getTable())
        ->where((new Order)->getKeyName(), $order->getKey())
        ->update([
            'owner_type' => $otherOwner->getMorphClass(),
            'owner_id' => (string) $otherOwner->getKey(),
        ]);

    app(SyncEventOrderRegistrationsOnFulfillment::class)->handle(
        new OrderFulfillmentRequired($order, 'txn-owner', 'stripe')
    );

    expect($registration->fresh()->status->getValue())->toBe('pending')
        ->and($registration->fresh()->payment_status)->toBe('paid');
});

it('fails closed when a split-connection listener starts inside an outer transaction', function (): void {
    config()->set('database.connections.secondary', config('database.connections.testing'));
    config()->set('events.models.registration', CrossConnectionEventRegistration::class);

    $order = eventFulfillmentLockOrder();
    $registration = eventFulfillmentLockRegistration($order);

    expect(fn (): mixed => app(SyncEventOrderRegistrationsOnFulfillment::class)->handle(
        new OrderFulfillmentRequired($order, 'txn-connection', 'stripe')
    ))->toThrow(LogicException::class, 'must start outside an existing transaction');

    expect($registration->fresh()->status->getValue())->toBe('pending');
});
