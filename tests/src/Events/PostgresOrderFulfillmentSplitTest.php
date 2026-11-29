<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Support\PostgresOrderSplitEnvironment;
use AIArmada\Events\Events\EventRegistrationApproved;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Commerce\EntryPoints\Listeners\SyncEventOrderRegistrationsOnFulfillment;
use AIArmada\Events\Features\Registrations\Models\EventRegistration;
use AIArmada\Orders\Events\OrderFulfillmentRequired;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\States\Canceled;
use AIArmada\Orders\States\Processing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event as EventFacade;

final class CrossConnectionChildRegistration extends EventRegistration
{
    protected $connection = 'pr43_child';
}

beforeEach(function (): void {
    if (! PostgresOrderSplitEnvironment::skipUnlessEnabled()) {
        $this->markTestSkipped('Set PR43_POSTGRES_CONCURRENCY=true with PostgreSQL DB_* settings.');
    }
});

function splitFulfillmentEnvironment(string $suffix): PostgresOrderSplitEnvironment
{
    return PostgresOrderSplitEnvironment::boot($suffix, [
        dirname(__DIR__, 3) . '/packages/events/database/migrations',
        dirname(__DIR__, 3) . '/packages/ticketing/database/migrations',
        dirname(__DIR__, 3) . '/packages/seating/database/migrations',
    ]);
}

function splitFulfillmentOrder(): Order
{
    return Order::create([
        'order_number' => 'ORD-SPLIT-' . mb_strtoupper(fake()->bothify('??####')),
        'status' => Processing::class,
        'currency' => 'USD',
        'subtotal' => 10000,
        'grand_total' => 10000,
    ]);
}

function splitFulfillmentRegistration(Order $order): EventRegistration
{
    return EventRegistration::factory()->create([
        'event_id' => Event::factory()->create()->getKey(),
        'status' => 'pending',
        'payment_status' => 'paid',
        'external_order_id' => (string) $order->getKey(),
        'external_order_type' => Order::class,
    ]);
}

it('confirms registrations on the child database while holding the order row lock', function (): void {
    $environment = splitFulfillmentEnvironment('events');

    try {
        $orderConnection = DB::connection($environment->orderConnectionName());
        $childConnection = DB::connection($environment->childConnectionName());

        $orderDatabase = (string) $orderConnection->selectOne('select current_database() as name')->name;
        $childDatabase = (string) $childConnection->selectOne('select current_database() as name')->name;

        expect($orderDatabase)->not->toBe($childDatabase)
            ->and($orderConnection->selectOne('select pg_backend_pid() as pid')->pid)
            ->not->toBe($childConnection->selectOne('select pg_backend_pid() as pid')->pid);

        $order = splitFulfillmentOrder();
        $registration = splitFulfillmentRegistration($order);
        $approvedLevels = [];

        EventFacade::listen(EventRegistrationApproved::class, function () use ($orderConnection, &$approvedLevels): void {
            $approvedLevels[] = $orderConnection->transactionLevel();
        });

        $listener = app(SyncEventOrderRegistrationsOnFulfillment::class);
        $event = new OrderFulfillmentRequired($order, 'txn-split-events', 'stripe');

        $listener->handle($event);

        $registration->refresh();

        expect($registration->status->getValue())->toBe('confirmed')
            ->and($registration->payment_status)->toBe('paid')
            ->and($approvedLevels)->toBe([0]);

        $listener->handle($event);

        expect(EventRegistration::query()
            ->where('external_order_id', $order->getKey())
            ->where('external_order_type', Order::class)
            ->count())->toBe(1)
            ->and($approvedLevels)->toBe([0]);
    } finally {
        $environment->tearDown();
    }
});

it('leaves registrations pending when the order terminal transition committed first', function (): void {
    $environment = splitFulfillmentEnvironment('events_terminal');

    try {
        $orderConnection = DB::connection($environment->orderConnectionName());
        $order = splitFulfillmentOrder();
        $registration = splitFulfillmentRegistration($order);

        $orderConnection->table((new Order)->getTable())
            ->where((new Order)->getKeyName(), $order->getKey())
            ->update(['status' => Canceled::$name]);

        app(SyncEventOrderRegistrationsOnFulfillment::class)->handle(
            new OrderFulfillmentRequired($order->fresh(), 'txn-split-terminal', 'stripe')
        );

        expect($registration->fresh()->status->getValue())->toBe('pending');
    } finally {
        $environment->tearDown();
    }
});

it('confirms registrations stored on a dedicated child connection', function (): void {
    $environment = splitFulfillmentEnvironment('events_child');

    try {
        $environment->migratePath(
            $environment->orderConnectionName(),
            dirname(__DIR__, 3) . '/packages/events/database/migrations',
        );

        config([
            'orders.database.connection' => null,
            'events.models.registration' => CrossConnectionChildRegistration::class,
            'events.notifications.welcome.enabled' => false,
        ]);

        DB::setDefaultConnection($environment->orderConnectionName());

        $order = splitFulfillmentOrder();
        $event = Event::factory()->create();
        $registration = new CrossConnectionChildRegistration;
        $registration->forceFill([
            'event_id' => $event->getKey(),
            'registration_no' => 'REG-CHILD-' . mb_strtoupper(fake()->bothify('??####')),
            'registration_type' => 'individual',
            'status' => 'pending',
            'source' => 'website',
            'total_participants' => 1,
            'payment_status' => 'pending',
            'external_order_id' => (string) $order->getKey(),
            'external_order_type' => Order::class,
        ])->save();

        $approvedLevels = [];

        EventFacade::listen(EventRegistrationApproved::class, function () use ($environment, &$approvedLevels): void {
            $approvedLevels[] = DB::connection($environment->orderConnectionName())->transactionLevel();
        });

        app(SyncEventOrderRegistrationsOnFulfillment::class)->handle(
            new OrderFulfillmentRequired($order, 'txn-split-child', 'stripe')
        );

        $registration->refresh();

        expect($registration->status->getValue())->toBe('confirmed')
            ->and($registration->payment_status)->toBe('paid')
            ->and($approvedLevels)->toBe([0])
            ->and(DB::connection($environment->childConnectionName())
                ->table((new EventRegistration)->getTable())
                ->where('external_order_id', $order->getKey())
                ->count())->toBe(1)
            ->and(DB::connection($environment->orderConnectionName())
                ->table((new EventRegistration)->getTable())
                ->count())->toBe(0);
    } finally {
        config([
            'events.models.registration' => null,
            'events.notifications.welcome.enabled' => true,
        ]);
        $environment->tearDown();
    }
});
