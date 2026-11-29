<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Orders\Events\OrderFulfillmentRequired;
use AIArmada\Orders\Features\Lifecycle\Actions\OrderFlaggedAsFraud;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\Models\OrderItem;
use AIArmada\Orders\States\Canceled;
use AIArmada\Orders\States\Fraud;
use AIArmada\Orders\States\Processing;
use AIArmada\Orders\States\Refunded;
use AIArmada\Ticketing\Features\Passes\EntryPoints\Listeners\IssuePassesOnFulfillment;
use AIArmada\Ticketing\Features\Passes\Models\Pass;
use AIArmada\Ticketing\Features\TicketTypes\Models\TicketType;
use Illuminate\Support\Facades\DB;

function issuePassesLockTicketType(): TicketType
{
    $host = TicketType::factory()->forHost(ticketingHost())->create();

    return TicketType::factory()->forHost(ticketingHost())->create([
        'ticketable_type' => TicketType::class,
        'ticketable_id' => $host->getKey(),
    ]);
}

function issuePassesLockOrder(int $quantity = 2): Order
{
    $ticketType = issuePassesLockTicketType();
    $order = Order::create([
        'order_number' => 'ORD-PASS-LOCK-' . mb_strtoupper(fake()->bothify('??####')),
        'status' => Processing::class,
        'currency' => 'USD',
        'subtotal' => 10000,
        'grand_total' => 10000,
    ]);

    OrderItem::create([
        'order_id' => $order->getKey(),
        'purchasable_type' => TicketType::class,
        'purchasable_id' => $ticketType->getKey(),
        'name' => 'Lock Test Ticket',
        'quantity' => $quantity,
        'unit_price' => 5000,
        'total' => 5000 * $quantity,
    ]);

    return $order->fresh();
}

it('does not issue passes when a terminal transition committed first', function (string $status): void {
    $order = issuePassesLockOrder();

    DB::table((new Order)->getTable())
        ->where((new Order)->getKeyName(), $order->getKey())
        ->update(['status' => $status]);

    app(IssuePassesOnFulfillment::class)->handle(
        new OrderFulfillmentRequired($order, 'txn-terminal', 'stripe')
    );

    expect(Pass::query()->withoutOwnerScope()->count())->toBe(0);
})->with([
    'canceled' => [Canceled::$name],
    'fraud' => [Fraud::$name],
    'refunded' => [Refunded::$name],
]);

it('does not issue passes after a fraud transition commits', function (): void {
    $order = issuePassesLockOrder();

    (new OrderFlaggedAsFraud($order->fresh(), 'Fraud review'))->handle();

    app(IssuePassesOnFulfillment::class)->handle(
        new OrderFulfillmentRequired($order, 'txn-fraud', 'stripe')
    );

    expect(Pass::query()->withoutOwnerScope()->count())->toBe(0);
});

it('issues passes once when fulfillment wins and replays idempotently', function (): void {
    $order = issuePassesLockOrder();
    $listener = app(IssuePassesOnFulfillment::class);
    $event = new OrderFulfillmentRequired($order, 'txn-fulfillment', 'stripe');

    $listener->handle($event);
    $listener->handle($event);

    expect(Pass::query()->withoutOwnerScope()->count())->toBe(2);
});

it('reads the order inside the transaction that writes passes', function (): void {
    $order = issuePassesLockOrder();
    $baseline = DB::transactionLevel();
    $transactionLevels = [];

    DB::listen(function ($query) use (&$transactionLevels, $order): void {
        if (str_contains($query->sql, '"' . $order->getTable() . '"')) {
            $transactionLevels[] = DB::transactionLevel();
        }
    });

    app(IssuePassesOnFulfillment::class)->handle(
        new OrderFulfillmentRequired($order, 'txn-transaction', 'stripe')
    );

    expect($transactionLevels)->not->toBeEmpty()
        ->and(min($transactionLevels))->toBeGreaterThan($baseline);
});

it('leaves passes unissued when the event owner does not match the persisted order owner', function (): void {
    $order = issuePassesLockOrder();
    $otherOwner = User::factory()->create();

    DB::table((new Order)->getTable())
        ->where((new Order)->getKeyName(), $order->getKey())
        ->update([
            'owner_type' => $otherOwner->getMorphClass(),
            'owner_id' => (string) $otherOwner->getKey(),
        ]);

    app(IssuePassesOnFulfillment::class)->handle(
        new OrderFulfillmentRequired($order, 'txn-owner', 'stripe')
    );

    expect(Pass::query()->withoutOwnerScope()->count())->toBe(0);
});
