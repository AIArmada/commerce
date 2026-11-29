<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Orders\Contracts\OrderOutboxWriter;
use AIArmada\Orders\Data\OutboxStatus;
use AIArmada\Orders\Enums\PaymentStatus;
use AIArmada\Orders\Enums\RefundStatus;
use AIArmada\Orders\Events\OrderFulfillmentRequired;
use AIArmada\Orders\Events\OrderPaid;
use AIArmada\Orders\Events\OrderProcessingStarted;
use AIArmada\Orders\Features\Lifecycle\Actions\FreeOrderConfirmed;
use AIArmada\Orders\Features\Lifecycle\Actions\OrderCanceled;
use AIArmada\Orders\Features\Lifecycle\Actions\OrderFlaggedAsFraud;
use AIArmada\Orders\Features\Outbox\Actions\RelayOrderOutbox;
use AIArmada\Orders\Features\Outbox\EntryPoints\Commands\RelayOrderOutboxCommand;
use AIArmada\Orders\Features\Payments\Actions\PaymentConfirmed;
use AIArmada\Orders\Features\Payments\Actions\RefundCompleted;
use AIArmada\Orders\Features\Payments\Actions\RegisterOrderRefund;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\OrdersServiceProvider;
use AIArmada\Orders\States\Canceled;
use AIArmada\Orders\States\Fraud;
use AIArmada\Orders\States\PendingPayment;
use AIArmada\Orders\States\Processing;
use AIArmada\Orders\States\Refunded;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Lorisleiva\Actions\ActionServiceProvider;

function makeOutboxRelayOrder(string $number, int $grandTotal = 10000): Order
{
    $order = new Order;
    $order->forceFill([
        'order_number' => $number,
        'status' => PendingPayment::class,
        'currency' => 'USD',
        'subtotal' => $grandTotal,
        'grand_total' => $grandTotal,
    ]);
    $order->save();

    return $order;
}

/**
 * @param  array<string, mixed>  $overrides
 */
function insertOutboxRelayRow(Order $order, array $overrides = []): string
{
    $id = (string) Str::uuid();

    DB::table(config('orders.database.tables.order_outbox', 'order_outbox_messages'))->insert([
        'id' => $id,
        'order_id' => $order->getKey(),
        'owner_type' => $order->owner_type,
        'owner_id' => $order->owner_id,
        'event_class' => OrderProcessingStarted::class,
        'transaction_id' => 'txn-relay-1',
        'gateway' => 'stripe',
        'status' => OutboxStatus::Pending->value,
        'attempts' => 0,
        'claimed_at' => null,
        'relayed_at' => null,
        'next_retry_at' => null,
        'last_error' => null,
        'created_at' => CarbonImmutable::now(),
        'updated_at' => CarbonImmutable::now(),
        ...$overrides,
    ]);

    return $id;
}

function outboxRelayRows(): array
{
    return DB::table(config('orders.database.tables.order_outbox', 'order_outbox_messages'))
        ->orderBy('event_class')
        ->get()
        ->all();
}

it('stages pending rows for the replayable events when payment confirms', function (): void {
    $order = makeOutboxRelayOrder('ORD-RELAY-STAGE-1');

    // Capture the commit hooks so the live dispatch does not mark the
    // staged rows before we assert them.
    captureAfterCommitHooks();

    (new PaymentConfirmed($order, 'txn-relay-stage-1', 'stripe', 10000))->handle();

    $rows = outboxRelayRows();

    expect($rows)->toHaveCount(2)
        ->and(array_column($rows, 'event_class'))->toBe([
            OrderFulfillmentRequired::class,
            OrderProcessingStarted::class,
        ])
        ->and(array_column($rows, 'status'))->toBe([OutboxStatus::Pending->value, OutboxStatus::Pending->value])
        ->and(array_column($rows, 'transaction_id'))->toBe(['txn-relay-stage-1', 'txn-relay-stage-1'])
        ->and(array_column($rows, 'gateway'))->toBe(['stripe', 'stripe']);

    // OrderPaid stays direct: invoice creation and payment emails are not replayable.
    expect(collect($rows)->pluck('event_class'))->not->toContain(OrderPaid::class);
});

it('stages pending rows when a free order confirms', function (): void {
    $order = makeOutboxRelayOrder('ORD-RELAY-STAGE-2', 0);

    captureAfterCommitHooks();

    (new FreeOrderConfirmed($order))->handle();

    $rows = outboxRelayRows();

    expect($rows)->toHaveCount(2)
        ->and(array_column($rows, 'gateway'))->toBe(['free', 'free']);
});

it('stages no rows for duplicate payment delivery', function (): void {
    $order = makeOutboxRelayOrder('ORD-RELAY-STAGE-3');

    (new PaymentConfirmed($order, 'txn-relay-stage-3', 'stripe', 10000))->handle();
    (new PaymentConfirmed($order, 'txn-relay-stage-3', 'stripe', 10000))->handle();

    expect(outboxRelayRows())->toHaveCount(2);
});

it('marks staged rows relayed when the live commit hooks run', function (): void {
    $order = makeOutboxRelayOrder('ORD-RELAY-STAGE-4');

    Event::fake([OrderProcessingStarted::class, OrderFulfillmentRequired::class, OrderPaid::class]);

    $invokeCommitHooks = captureAfterCommitHooks();

    $result = (new PaymentConfirmed($order, 'txn-relay-stage-4', 'stripe', 10000))->handle();

    expect($result->status)->toBeInstanceOf(Processing::class);

    $invokeCommitHooks();

    Event::assertDispatched(OrderPaid::class);
    Event::assertDispatched(OrderProcessingStarted::class);
    Event::assertDispatched(OrderFulfillmentRequired::class);

    $rows = outboxRelayRows();

    expect($rows)->toHaveCount(2)
        ->and(array_column($rows, 'status'))->toBe([OutboxStatus::Relayed->value, OutboxStatus::Relayed->value]);
});

it('marks staged rows relayed through the live commit path', function (): void {
    $order = makeOutboxRelayOrder('ORD-RELAY-STAGE-5');

    (new PaymentConfirmed($order, 'txn-relay-stage-5', 'stripe', 10000))->handle();

    $rows = outboxRelayRows();

    expect($rows)->toHaveCount(2)
        ->and(array_column($rows, 'status'))->toBe([OutboxStatus::Relayed->value, OutboxStatus::Relayed->value]);
});

it('relays backdated pending rows and marks them relayed', function (): void {
    $order = makeOutboxRelayOrder('ORD-RELAY-1');

    Event::fake([OrderProcessingStarted::class, OrderFulfillmentRequired::class]);

    $id = insertOutboxRelayRow($order, [
        'event_class' => OrderFulfillmentRequired::class,
        'created_at' => CarbonImmutable::now()->subMinutes(10),
    ]);

    $result = app(RelayOrderOutbox::class)->execute();

    expect($result['relayed'])->toBe(1);

    Event::assertDispatched(
        OrderFulfillmentRequired::class,
        fn (OrderFulfillmentRequired $event): bool => $event->order->is($order)
            && $event->transactionId === 'txn-relay-1'
            && $event->gateway === 'stripe'
    );

    $row = DB::table(config('orders.database.tables.order_outbox', 'order_outbox_messages'))->find($id);

    expect($row->status)->toBe(OutboxStatus::Relayed->value)
        ->and($row->relayed_at)->not->toBeNull();
});

it('skips rows within the grace window', function (): void {
    $order = makeOutboxRelayOrder('ORD-RELAY-2');

    Event::fake([OrderProcessingStarted::class]);

    insertOutboxRelayRow($order);

    $result = app(RelayOrderOutbox::class)->execute();

    expect($result['relayed'])->toBe(0)
        ->and($result['skipped'])->toBe(0);

    Event::assertNotDispatched(OrderProcessingStarted::class);

    expect(outboxRelayRows()[0]->status)->toBe(OutboxStatus::Pending->value);
});

it('dispatches inside the order owner context', function (): void {
    $order = makeOutboxRelayOrder('ORD-RELAY-3');

    Queue::fake();

    $seen = [];
    Event::listen(OrderProcessingStarted::class, function () use (&$seen): void {
        $seen[] = OwnerContext::resolve();
    });

    insertOutboxRelayRow($order, [
        'created_at' => CarbonImmutable::now()->subMinutes(10),
    ]);

    app(RelayOrderOutbox::class)->execute();

    expect($seen)->toHaveCount(1)
        ->and($seen[0]->is($order->owner))->toBeTrue();
});

it('fails with backoff when dispatch throws, then deads after max attempts', function (): void {
    config()->set('orders.outbox.max_attempts', 2);
    config()->set('orders.outbox.retry_base_seconds', 60);

    $order = makeOutboxRelayOrder('ORD-RELAY-4');

    Queue::fake();

    Event::listen(OrderProcessingStarted::class, function (): void {
        throw new RuntimeException('boom');
    });

    $table = config('orders.database.tables.order_outbox', 'order_outbox_messages');

    $id = insertOutboxRelayRow($order, [
        'created_at' => CarbonImmutable::now()->subMinutes(10),
    ]);

    $result = app(RelayOrderOutbox::class)->execute();

    expect($result['failed'])->toBe(1);

    $row = DB::table($table)->find($id);

    expect($row->status)->toBe(OutboxStatus::Failed->value)
        ->and((int) $row->attempts)->toBe(1)
        ->and($row->next_retry_at)->not->toBeNull()
        ->and($row->last_error)->toContain('boom');

    // Not due yet: relay leaves it alone.
    expect(app(RelayOrderOutbox::class)->execute()['failed'])->toBe(0);

    DB::table($table)->where('id', $id)->update([
        'next_retry_at' => CarbonImmutable::now()->subMinute(),
    ]);

    $result = app(RelayOrderOutbox::class)->execute();

    expect($result['dead'])->toBe(1)
        ->and(DB::table($table)->find($id)->status)->toBe(OutboxStatus::Dead->value);
});

it('deads unknown event classes immediately without dispatching', function (): void {
    $order = makeOutboxRelayOrder('ORD-RELAY-5');

    Event::fake([OrderProcessingStarted::class]);

    $table = config('orders.database.tables.order_outbox', 'order_outbox_messages');

    $id = insertOutboxRelayRow($order, [
        'event_class' => 'App\\Removed\\Nope',
        'created_at' => CarbonImmutable::now()->subMinutes(10),
    ]);

    $result = app(RelayOrderOutbox::class)->execute();

    expect($result['dead'])->toBe(1)
        ->and(DB::table($table)->find($id)->status)->toBe(OutboxStatus::Dead->value);

    Event::assertNotDispatched(OrderProcessingStarted::class);
});

it('deads rows whose order is gone', function (): void {
    $order = makeOutboxRelayOrder('ORD-RELAY-6');

    $table = config('orders.database.tables.order_outbox', 'order_outbox_messages');

    $id = insertOutboxRelayRow($order, [
        'created_at' => CarbonImmutable::now()->subMinutes(10),
    ]);

    $order->delete();

    $result = app(RelayOrderOutbox::class)->execute();

    expect($result['dead'])->toBe(1)
        ->and(DB::table($table)->find($id)->status)->toBe(OutboxStatus::Dead->value);
});

it('runs as an artisan command', function (): void {
    $order = makeOutboxRelayOrder('ORD-RELAY-7');

    Event::fake([OrderProcessingStarted::class]);

    insertOutboxRelayRow($order, [
        'created_at' => CarbonImmutable::now()->subMinutes(10),
    ]);

    // ActionServiceProvider is discovery-registered in host apps; the
    // suite TestCase only loads explicit providers.
    app()->register(ActionServiceProvider::class);
    app()->register(OrdersServiceProvider::class);

    $this->artisan('orders:outbox-relay')
        ->expectsOutputToContain('relayed: 1')
        ->assertSuccessful();

    Event::assertDispatched(OrderProcessingStarted::class);
});

it('suppresses staged rows when the order is cancelled', function (): void {
    $order = makeOutboxRelayOrder('ORD-RELAY-CANCEL');

    // Capture the live commit hooks so the staged rows stay pending,
    // simulating a crash between commit and dispatch.
    captureAfterCommitHooks();
    (new PaymentConfirmed($order, 'txn-relay-cancel', 'stripe', 10000))->handle();

    expect(outboxRelayRows())->toHaveCount(2);

    (new OrderCanceled($order->fresh(), 'Customer request'))->handle();

    expect($order->fresh()->status)->toBeInstanceOf(Canceled::class);

    foreach (outboxRelayRows() as $row) {
        expect($row->status)->toBe(OutboxStatus::Suppressed->value);
    }

    Event::fake([OrderFulfillmentRequired::class, OrderProcessingStarted::class]);

    $result = app(RelayOrderOutbox::class)->execute();

    expect($result['relayed'])->toBe(0)
        ->and($result['suppressed'])->toBe(0);

    Event::assertNotDispatched(OrderFulfillmentRequired::class);
    Event::assertNotDispatched(OrderProcessingStarted::class);
});

it('relay suppresses aged rows for cancelled orders instead of dispatching', function (): void {
    $order = makeOutboxRelayOrder('ORD-RELAY-CANCEL2');
    (new OrderCanceled($order, 'Customer request'))->handle();

    Event::fake([OrderFulfillmentRequired::class]);

    $id = insertOutboxRelayRow($order->fresh(), [
        'event_class' => OrderFulfillmentRequired::class,
        'created_at' => CarbonImmutable::now()->subMinutes(10),
    ]);

    $result = app(RelayOrderOutbox::class)->execute();

    expect($result['suppressed'])->toBe(1)
        ->and($result['relayed'])->toBe(0);

    Event::assertNotDispatched(OrderFulfillmentRequired::class);

    $table = config('orders.database.tables.order_outbox', 'order_outbox_messages');

    expect(DB::table($table)->find($id)->status)->toBe(OutboxStatus::Suppressed->value);
});

it('suppresses staged rows when the order is fully refunded', function (): void {
    $order = makeOutboxRelayOrder('ORD-RELAY-REFUND');

    captureAfterCommitHooks();
    (new PaymentConfirmed($order, 'txn-relay-refund', 'stripe', 10000))->handle();

    $payment = $order->payments()->where('status', PaymentStatus::Completed)->firstOrFail();

    $refund = $order->refunds()->create([
        'payment_id' => $payment->getKey(),
        'gateway' => $payment->gateway,
        'amount' => 10000,
        'currency' => $order->currency,
        'status' => RefundStatus::Pending,
        'reason' => 'Full refund',
    ]);

    (new RefundCompleted($refund, 'txn-refund-1'))->handle();

    expect($order->fresh()->status)->toBeInstanceOf(Refunded::class);

    foreach (outboxRelayRows() as $row) {
        expect($row->status)->toBe(OutboxStatus::Suppressed->value);
    }
});

it('live dispatch skips replayable events when cancel commits before the commit hooks run', function (): void {
    $order = makeOutboxRelayOrder('ORD-RELAY-LIVE1');

    $flushHooks = captureAfterCommitHooks();
    (new PaymentConfirmed($order, 'txn-live-1', 'stripe', 10000))->handle();
    (new OrderCanceled($order->fresh(), 'Customer request'))->handle();

    Event::fake();

    $flushHooks();

    Event::assertNotDispatched(OrderFulfillmentRequired::class);
    Event::assertNotDispatched(OrderProcessingStarted::class);
    // The payment really happened: its non-replayable event still fires.
    Event::assertDispatched(OrderPaid::class);

    foreach (outboxRelayRows() as $row) {
        expect($row->status)->toBe(OutboxStatus::Suppressed->value);
    }
});

it('live dispatch skips replayable events for free orders cancelled before the commit hooks run', function (): void {
    $order = makeOutboxRelayOrder('ORD-RELAY-LIVE2', 0);

    $flushHooks = captureAfterCommitHooks();
    (new FreeOrderConfirmed($order))->handle();
    (new OrderCanceled($order->fresh(), 'Customer request'))->handle();

    Event::fake();

    $flushHooks();

    Event::assertNotDispatched(OrderFulfillmentRequired::class);
    Event::assertNotDispatched(OrderProcessingStarted::class);

    foreach (outboxRelayRows() as $row) {
        expect($row->status)->toBe(OutboxStatus::Suppressed->value);
    }
});

it('suppresses staged rows when a processed refund completes the full amount', function (): void {
    $order = makeOutboxRelayOrder('ORD-RELAY-REFPROC');

    captureAfterCommitHooks();
    (new PaymentConfirmed($order, 'txn-relay-refproc', 'stripe', 10000))->handle();

    (new RegisterOrderRefund)->execute($order->fresh(), 10000, 'txn-refproc-1', 'Returned items');

    expect($order->fresh()->status)->toBeInstanceOf(Refunded::class);

    foreach (outboxRelayRows() as $row) {
        expect($row->status)->toBe(OutboxStatus::Suppressed->value);
    }
});

it('does not suppress staged rows on partial processed refund', function (): void {
    $order = makeOutboxRelayOrder('ORD-RELAY-REFPROC-PART');

    captureAfterCommitHooks();
    (new PaymentConfirmed($order, 'txn-relay-refproc-part', 'stripe', 10000))->handle();

    (new RegisterOrderRefund)->execute($order->fresh(), 4000, 'txn-refproc-part-1', 'Partial return');

    expect($order->fresh()->status)->toBeInstanceOf(Processing::class);

    foreach (outboxRelayRows() as $row) {
        expect($row->status)->toBe(OutboxStatus::Pending->value);
    }
});

it('suppresses staged rows when the order is flagged as fraud', function (): void {
    $order = makeOutboxRelayOrder('ORD-RELAY-FRAUD');

    captureAfterCommitHooks();
    (new PaymentConfirmed($order, 'txn-relay-fraud', 'stripe', 10000))->handle();
    (new OrderFlaggedAsFraud($order->fresh(), 'Stolen card'))->handle();

    expect($order->fresh()->status)->toBeInstanceOf(Fraud::class);

    foreach (outboxRelayRows() as $row) {
        expect($row->status)->toBe(OutboxStatus::Suppressed->value);
    }
});

it('relay suppresses aged rows for fraud orders instead of dispatching', function (): void {
    $order = makeOutboxRelayOrder('ORD-RELAY-FRAUD2');

    captureAfterCommitHooks();
    (new PaymentConfirmed($order, 'txn-relay-fraud2', 'stripe', 10000))->handle();
    (new OrderFlaggedAsFraud($order->fresh(), 'Stolen card'))->handle();

    Event::fake([OrderFulfillmentRequired::class]);

    // Escaped row (staged outside the suppressed set): the relay must
    // still refuse to dispatch for a fraud order.
    $id = insertOutboxRelayRow($order->fresh(), [
        'event_class' => OrderFulfillmentRequired::class,
        'created_at' => CarbonImmutable::now()->subMinutes(10),
    ]);

    $result = app(RelayOrderOutbox::class)->execute();

    expect($result['suppressed'])->toBe(1)
        ->and($result['relayed'])->toBe(0);

    Event::assertNotDispatched(OrderFulfillmentRequired::class);

    $table = config('orders.database.tables.order_outbox', 'order_outbox_messages');

    expect(DB::table($table)->find($id)->status)->toBe(OutboxStatus::Suppressed->value);
});

it('live dispatch skips replayable events when fraud is flagged before the commit hooks run', function (): void {
    $order = makeOutboxRelayOrder('ORD-RELAY-FRAUD3');

    $flushHooks = captureAfterCommitHooks();
    (new PaymentConfirmed($order, 'txn-relay-fraud3', 'stripe', 10000))->handle();
    (new OrderFlaggedAsFraud($order->fresh(), 'Stolen card'))->handle();

    Event::fake();

    $flushHooks();

    Event::assertNotDispatched(OrderFulfillmentRequired::class);
    Event::assertNotDispatched(OrderProcessingStarted::class);
    Event::assertDispatched(OrderPaid::class);
});

it('does not suppress staged rows on partial refund', function (): void {
    $order = makeOutboxRelayOrder('ORD-RELAY-PARTIAL');

    captureAfterCommitHooks();
    (new PaymentConfirmed($order, 'txn-relay-partial', 'stripe', 10000))->handle();

    $payment = $order->payments()->where('status', PaymentStatus::Completed)->firstOrFail();

    $refund = $order->refunds()->create([
        'payment_id' => $payment->getKey(),
        'gateway' => $payment->gateway,
        'amount' => 4000,
        'currency' => $order->currency,
        'status' => RefundStatus::Pending,
        'reason' => 'Partial refund',
    ]);

    Event::fake([OrderFulfillmentRequired::class, OrderProcessingStarted::class]);

    (new RefundCompleted($refund, 'txn-refund-partial'))->handle();

    expect($order->fresh()->status)->toBeInstanceOf(Processing::class);

    foreach (outboxRelayRows() as $row) {
        expect($row->status)->toBe(OutboxStatus::Pending->value);
    }
});

it('rejects invalid relay batch limits', function (): void {
    expect(fn () => app(RelayOrderOutbox::class)->execute(0))
        ->toThrow(InvalidArgumentException::class);

    $this->app->make(Kernel::class)->registerCommand(new RelayOrderOutboxCommand);

    $this->artisan('orders:outbox-relay', ['--limit' => 'invalid'])
        ->assertExitCode(2);
});

it('skips previously relayed rows during live dispatch', function (): void {
    $order = makeOutboxRelayOrder('ORD-RELAY-LIVE-RACE');

    Event::fake([OrderProcessingStarted::class, OrderFulfillmentRequired::class]);

    $alreadyRelayed = insertOutboxRelayRow($order, [
        'event_class' => OrderProcessingStarted::class,
        'status' => OutboxStatus::Relayed->value,
    ]);
    $pending = insertOutboxRelayRow($order, [
        'event_class' => OrderFulfillmentRequired::class,
    ]);

    $writer = app(OrderOutboxWriter::class);
    $writer->dispatchReplayable((string) $order->getKey(), [$alreadyRelayed, $pending], 'txn-relay-1', 'stripe');
    $writer->dispatchReplayable((string) $order->getKey(), [$alreadyRelayed, $pending], 'txn-relay-1', 'stripe');

    Event::assertNotDispatched(OrderProcessingStarted::class);
    Event::assertDispatchedTimes(OrderFulfillmentRequired::class, 1);

    expect(array_column(outboxRelayRows(), 'status'))->toBe([OutboxStatus::Relayed->value, OutboxStatus::Relayed->value]);
});

it('leaves a claimed outbox row to its relay worker', function (): void {
    $order = makeOutboxRelayOrder('ORD-RELAY-CLAIMED');

    Event::fake([OrderProcessingStarted::class, OrderFulfillmentRequired::class]);

    $claimed = insertOutboxRelayRow($order, [
        'event_class' => OrderProcessingStarted::class,
        'status' => OutboxStatus::Relaying->value,
        'claimed_at' => CarbonImmutable::now(),
    ]);

    app(OrderOutboxWriter::class)->dispatchReplayable((string) $order->getKey(), [$claimed], 'txn-relay-1', 'stripe');

    Event::assertNotDispatched(OrderProcessingStarted::class);
    Event::assertNotDispatched(OrderFulfillmentRequired::class);
    expect(outboxRelayRows()[0]->status)->toBe(OutboxStatus::Relaying->value);
});

it('blocks live outbox dispatch across owner boundaries', function (): void {
    config()->set('orders.owner.enabled', true);
    config()->set('orders.owner.include_global', false);

    $owner = User::factory()->create();
    $other = User::factory()->create();
    $order = OwnerContext::withOwner($owner, fn (): Order => makeOutboxRelayOrder('ORD-RELAY-OWNER-BOUNDARY'));

    Event::fake([OrderProcessingStarted::class, OrderFulfillmentRequired::class]);
    $id = insertOutboxRelayRow($order);

    expect(fn () => OwnerContext::withOwner($other, fn () => app(OrderOutboxWriter::class)->dispatchReplayable((string) $order->getKey(), [$id], 'txn-relay-1', 'stripe')))
        ->toThrow(RuntimeException::class, 'Cross-owner mutation blocked');

    Event::assertNotDispatched(OrderProcessingStarted::class);
    expect(outboxRelayRows()[0]->status)->toBe(OutboxStatus::Pending->value);

    OwnerContext::withOwner($owner, fn () => app(OrderOutboxWriter::class)->dispatchReplayable((string) $order->getKey(), [$id], 'txn-relay-1', 'stripe'));

    Event::assertDispatchedTimes(OrderProcessingStarted::class, 1);
    expect(outboxRelayRows()[0]->status)->toBe(OutboxStatus::Relayed->value);
});

it('does not dispatch unstaged events when the outbox is enabled', function (): void {
    config()->set('orders.outbox.enabled', true);
    $order = makeOutboxRelayOrder('ORD-RELAY-UNSTAGED');

    Event::fake([OrderProcessingStarted::class, OrderFulfillmentRequired::class]);

    app(OrderOutboxWriter::class)->dispatchReplayable((string) $order->getKey(), [null, null], 'txn-relay-1', 'stripe');

    Event::assertNotDispatched(OrderProcessingStarted::class);
    Event::assertNotDispatched(OrderFulfillmentRequired::class);
});

it('suppresses the next live event when cancellation commits during the first listener', function (): void {
    $order = makeOutboxRelayOrder('ORD-RELAY-CANCEL-MID');

    $processingId = insertOutboxRelayRow($order, ['event_class' => OrderProcessingStarted::class]);
    $fulfillmentId = insertOutboxRelayRow($order, ['event_class' => OrderFulfillmentRequired::class]);

    $fulfilled = false;

    Event::listen(OrderProcessingStarted::class, static function () use ($order): void {
        (new OrderCanceled($order->fresh(), 'Cancelled mid-dispatch'))->handle();
    });
    Event::listen(OrderFulfillmentRequired::class, static function () use (&$fulfilled): void {
        $fulfilled = true;
    });

    app(OrderOutboxWriter::class)->dispatchReplayable(
        (string) $order->getKey(),
        [$processingId, $fulfillmentId],
        'txn-relay-1',
        'stripe',
    );

    $table = config('orders.database.tables.order_outbox', 'order_outbox_messages');

    expect($fulfilled)->toBeFalse()
        ->and(DB::table($table)->find($processingId)->status)->toBe(OutboxStatus::Relayed->value)
        ->and(DB::table($table)->find($fulfillmentId)->status)->toBe(OutboxStatus::Suppressed->value);
});

it('keeps the first live event relayed when the second listener fails and retries only the second', function (): void {
    $order = makeOutboxRelayOrder('ORD-RELAY-SECOND-FAIL');

    $processingId = insertOutboxRelayRow($order, [
        'event_class' => OrderProcessingStarted::class,
        'created_at' => CarbonImmutable::now()->subMinutes(10),
    ]);
    $fulfillmentId = insertOutboxRelayRow($order, [
        'event_class' => OrderFulfillmentRequired::class,
        'created_at' => CarbonImmutable::now()->subMinutes(10),
    ]);

    $fail = true;

    Event::listen(OrderFulfillmentRequired::class, static function () use (&$fail): void {
        if ($fail) {
            throw new RuntimeException('fulfillment boom');
        }
    });

    expect(fn (): mixed => app(OrderOutboxWriter::class)->dispatchReplayable(
        (string) $order->getKey(),
        [$processingId, $fulfillmentId],
        'txn-relay-1',
        'stripe',
    ))->toThrow(RuntimeException::class, 'fulfillment boom');

    $table = config('orders.database.tables.order_outbox', 'order_outbox_messages');

    expect(DB::table($table)->find($processingId)->status)->toBe(OutboxStatus::Relayed->value)
        ->and(DB::table($table)->find($fulfillmentId)->status)->toBe(OutboxStatus::Failed->value)
        ->and((int) DB::table($table)->find($fulfillmentId)->attempts)->toBe(1);

    $fail = false;
    DB::table($table)->where('id', $fulfillmentId)->update([
        'next_retry_at' => CarbonImmutable::now()->subMinute(),
    ]);

    expect(app(RelayOrderOutbox::class)->execute()['relayed'])->toBe(1)
        ->and(DB::table($table)->find($fulfillmentId)->status)->toBe(OutboxStatus::Relayed->value);
});

it('does not let a stale live worker finalize a newer claim', function (): void {
    $order = makeOutboxRelayOrder('ORD-RELAY-STALE-LIVE');
    $id = insertOutboxRelayRow($order, ['event_class' => OrderProcessingStarted::class]);

    Event::listen(OrderProcessingStarted::class, static function () use ($id): void {
        DB::table(config('orders.database.tables.order_outbox', 'order_outbox_messages'))
            ->where('id', $id)
            ->update([
                'status' => OutboxStatus::Relaying->value,
                'claim_token' => 'newer-claim-token',
                'attempts' => 2,
                'claimed_at' => CarbonImmutable::now(),
            ]);
    });

    app(OrderOutboxWriter::class)->dispatchReplayable((string) $order->getKey(), [$id], 'txn-relay-1', 'stripe');

    $row = DB::table(config('orders.database.tables.order_outbox', 'order_outbox_messages'))->find($id);

    expect($row->status)->toBe(OutboxStatus::Relaying->value)
        ->and($row->claim_token)->toBe('newer-claim-token')
        ->and((int) $row->attempts)->toBe(2);
});

it('does not let a stale relay worker finalize a newer claim', function (): void {
    $order = makeOutboxRelayOrder('ORD-RELAY-STALE-RELAY');
    $id = insertOutboxRelayRow($order, [
        'event_class' => OrderProcessingStarted::class,
        'created_at' => CarbonImmutable::now()->subMinutes(10),
    ]);

    Event::listen(OrderProcessingStarted::class, static function () use ($id): void {
        DB::table(config('orders.database.tables.order_outbox', 'order_outbox_messages'))
            ->where('id', $id)
            ->update([
                'status' => OutboxStatus::Relaying->value,
                'claim_token' => 'newer-relay-token',
                'attempts' => 2,
                'claimed_at' => CarbonImmutable::now(),
            ]);
    });

    app(RelayOrderOutbox::class)->execute();

    $row = DB::table(config('orders.database.tables.order_outbox', 'order_outbox_messages'))->find($id);

    expect($row->status)->toBe(OutboxStatus::Relaying->value)
        ->and($row->claim_token)->toBe('newer-relay-token')
        ->and((int) $row->attempts)->toBe(2);
});
