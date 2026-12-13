<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Orders\Events\OrderCanceled as OrderCanceledEvent;
use AIArmada\Orders\Events\OrderFlaggedAsFraud as OrderFlaggedAsFraudEvent;
use AIArmada\Orders\Events\OrderFulfillmentRequired;
use AIArmada\Orders\Events\OrderRefunded as OrderRefundedEvent;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\Models\OrderItem;
use AIArmada\Orders\States\Canceled;
use AIArmada\Orders\States\Fraud;
use AIArmada\Orders\States\Processing;
use AIArmada\Orders\States\Refunded;
use AIArmada\Ticketing\Features\Passes\Actions\ActivatePassAction;
use AIArmada\Ticketing\Features\Passes\Actions\RevokePassesForOrderAction;
use AIArmada\Ticketing\Features\Passes\Actions\UsePassAction;
use AIArmada\Ticketing\Features\Passes\EntryPoints\Listeners\IssuePassesOnFulfillment;
use AIArmada\Ticketing\Features\Passes\Models\Pass;
use AIArmada\Ticketing\Features\TicketTypes\Models\TicketType;
use Illuminate\Support\Facades\DB;

function terminalRevocationTicketType(): TicketType
{
    $host = TicketType::factory()->forHost(ticketingHost())->create();

    return TicketType::factory()->forHost(ticketingHost())->create([
        'ticketable_type' => TicketType::class,
        'ticketable_id' => $host->getKey(),
    ]);
}

function terminalRevocationOrder(int $quantity = 2): Order
{
    $ticketType = terminalRevocationTicketType();
    $order = Order::create([
        'order_number' => 'ORD-TERMINAL-' . mb_strtoupper(fake()->bothify('??####')),
        'status' => Processing::class,
        'currency' => 'USD',
        'subtotal' => 10000,
        'grand_total' => 10000,
    ]);

    OrderItem::create([
        'order_id' => $order->getKey(),
        'purchasable_type' => TicketType::class,
        'purchasable_id' => $ticketType->getKey(),
        'name' => 'Terminal Test Ticket',
        'quantity' => $quantity,
        'unit_price' => 5000,
        'total' => 5000 * $quantity,
    ]);

    return $order->fresh();
}

function terminalRevocationIssue(Order $order): void
{
    app(IssuePassesOnFulfillment::class)->handle(
        new OrderFulfillmentRequired($order, 'txn-terminal-issue', 'stripe')
    );
}

function terminalRevocationStatus(Order $order, string $status): Order
{
    DB::table((new Order)->getTable())
        ->where((new Order)->getKeyName(), $order->getKey())
        ->update(['status' => $status]);

    return $order->fresh();
}

it('revokes every eligible pass when an order cancel event is replayed', function (): void {
    $order = terminalRevocationOrder();
    terminalRevocationIssue($order);

    $canceled = terminalRevocationStatus($order, Canceled::$name);
    $event = new OrderCanceledEvent($canceled, 'Customer request');

    event($event);
    $revokedAt = Pass::query()->withoutOwnerScope()->orderBy('id')
        ->pluck('revoked_at')
        ->map(static fn (mixed $value): ?string => $value?->toIso8601String())
        ->all();

    event($event);

    expect(Pass::query()->withoutOwnerScope()->count())->toBe(2)
        ->and(Pass::query()->withoutOwnerScope()->where('status', 'revoked')->count())->toBe(2)
        ->and(Pass::query()->withoutOwnerScope()->orderBy('id')->pluck('revoked_at')
            ->map(static fn (mixed $value): ?string => $value?->toIso8601String())
            ->all())->toBe($revokedAt);
});

it('revokes passes when an order is flagged as fraud', function (): void {
    $order = terminalRevocationOrder(1);
    terminalRevocationIssue($order);

    $flagged = terminalRevocationStatus($order, Fraud::$name);

    event(new OrderFlaggedAsFraudEvent($flagged, 'Chargeback pattern'));

    expect(Pass::query()->withoutOwnerScope()->where('status', 'revoked')->count())->toBe(1);
});

it('revokes passes only after a full refund reaches the refunded state', function (): void {
    $order = terminalRevocationOrder(1);
    terminalRevocationIssue($order);

    event(new OrderRefundedEvent($order, 10000, 'Partial refund', 'refund-partial', now()->toIso8601String(), [
        'event_registration_scope' => 'selected',
    ]));

    expect(Pass::query()->withoutOwnerScope()->where('status', 'issued')->count())->toBe(1);

    $refunded = terminalRevocationStatus($order, Refunded::$name);

    event(new OrderRefundedEvent($refunded, 10000, 'Full refund', 'refund-full', now()->toIso8601String(), [
        'event_registration_scope' => 'full_order',
    ]));

    expect(Pass::query()->withoutOwnerScope()->where('status', 'revoked')->count())->toBe(1);
});

it('revokes used passes without clearing their use timestamp', function (): void {
    $order = terminalRevocationOrder(1);
    terminalRevocationIssue($order);

    $pass = Pass::query()->withoutOwnerScope()->firstOrFail();
    app(ActivatePassAction::class)->handle($pass);
    app(UsePassAction::class)->handle($pass->fresh());

    $usedAt = $pass->fresh()->used_at;

    $canceled = terminalRevocationStatus($order, Canceled::$name);

    event(new OrderCanceledEvent($canceled, 'Customer request'));

    expect($pass->fresh()->status->getValue())->toBe('revoked')
        ->and($pass->fresh()->used_at)->toEqual($usedAt);
});

it('leaves expired, pending, revoked, and unrelated passes untouched', function (): void {
    $order = terminalRevocationOrder();
    terminalRevocationIssue($order);

    $passes = Pass::query()->withoutOwnerScope()->orderBy('id')->get();
    $expired = $passes[0];
    DB::table((new Pass)->getTable())
        ->where((new Pass)->getKeyName(), $expired->getKey())
        ->update(['status' => 'expired']);

    $alreadyRevoked = $passes[1];
    app(RevokePassesForOrderAction::class)->handle((string) $order->getKey(), 'Pre-revoked');

    $pending = Pass::factory()->forHost(ticketingHost())->create([
        'status' => 'pending',
        'metadata' => ['order_id' => (string) $order->getKey()],
    ]);

    $unrelated = Pass::factory()->forHost(ticketingHost())->create([
        'status' => 'issued',
        'issued_at' => now(),
        'metadata' => ['order_id' => 'another-order'],
    ]);

    $canceled = terminalRevocationStatus($order, Canceled::$name);

    event(new OrderCanceledEvent($canceled, 'Customer request'));

    expect($expired->fresh()->status->getValue())->toBe('expired')
        ->and($pending->fresh()->status->getValue())->toBe('pending')
        ->and($alreadyRevoked->fresh()->status->getValue())->toBe('revoked')
        ->and($unrelated->fresh()->status->getValue())->toBe('issued');
});

it('does not revoke passes owned by a different owner than the order', function (): void {
    config()->set('orders.owner.enabled', true);
    config()->set('ticketing.owner.enabled', true);

    $owner = User::factory()->create();
    $otherOwner = User::factory()->create();

    [, $order] = OwnerContext::withOwner($owner, function (): array {
        $ticketType = terminalRevocationTicketType();
        $order = Order::create([
            'order_number' => 'ORD-OWNER-' . mb_strtoupper(fake()->bothify('??####')),
            'status' => Processing::class,
            'currency' => 'USD',
            'subtotal' => 5000,
            'grand_total' => 5000,
        ]);

        OrderItem::create([
            'order_id' => $order->getKey(),
            'purchasable_type' => TicketType::class,
            'purchasable_id' => $ticketType->getKey(),
            'name' => 'Owner Scope Ticket',
            'quantity' => 1,
            'unit_price' => 5000,
            'total' => 5000,
        ]);

        return [$ticketType, $order->fresh()];
    });

    OwnerContext::withOwner($owner, fn () => terminalRevocationIssue($order));

    DB::table((new Order)->getTable())
        ->where((new Order)->getKeyName(), $order->getKey())
        ->update([
            'status' => Canceled::$name,
            'owner_type' => $otherOwner->getMorphClass(),
            'owner_id' => (string) $otherOwner->getKey(),
        ]);

    $canceled = $order->fresh();

    event(new OrderCanceledEvent($canceled, 'Customer request'));

    expect(Pass::query()->withoutOwnerScope()->where('status', 'issued')->count())->toBe(1);
});
