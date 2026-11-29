<?php

declare(strict_types=1);

namespace AIArmada\Orders\Features\Outbox\Persistence;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScope;
use AIArmada\Orders\Contracts\OrderOutboxWriter;
use AIArmada\Orders\Data\OutboxStatus;
use AIArmada\Orders\Events\OrderFulfillmentRequired;
use AIArmada\Orders\Events\OrderProcessingStarted;
use AIArmada\Orders\Features\Outbox\Models\OrderOutboxMessage;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\States\Canceled;
use AIArmada\Orders\States\Fraud;
use AIArmada\Orders\States\Refunded;
use AIArmada\Orders\Support\AssertsOrderOwnerBoundary;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * In-transaction staging for the order outbox.
 */
final readonly class OrderOutbox implements OrderOutboxWriter
{
    use AssertsOrderOwnerBoundary;

    /**
     * Stage one replayable event row. Call inside the caller's transaction
     * so the row commits atomically with the order state change.
     *
     * @return string|null The staged row id, or null when the outbox is disabled.
     */
    public function stage(string $orderId, string $eventClass, string $transactionId, string $gateway): ?string
    {
        if (! config('orders.outbox.enabled', true)) {
            return null;
        }

        if (! in_array($eventClass, OrderOutboxMessage::REPLAYABLE_EVENTS, true)) {
            throw new InvalidArgumentException("Event class is not replayable through the order outbox: {$eventClass}.");
        }

        $order = Order::query()->forOwner()->findOrFail($orderId);

        $this->assertOwnerBoundaryForMutation($order, __METHOD__);

        return OwnerContext::withOwner(OwnerContext::fromTypeAndIdOrFail($order->owner_type, $order->owner_id), static fn (): string => OrderOutboxMessage::query()->create([
            'order_id' => $order->getKey(),
            'owner_type' => $order->owner_type,
            'owner_id' => $order->owner_id,
            'event_class' => $eventClass,
            'transaction_id' => $transactionId,
            'gateway' => $gateway,
            'status' => OutboxStatus::Pending,
        ])->getKey());
    }

    /**
     * Terminally suppress an order's unrelayed rows. Call inside the
     * caller's transaction (cancel, full refund) so suppression commits
     * atomically with the lifecycle change: the relay's conditional
     * claim only picks up pending/failed rows, so a suppressed row can
     * never dispatch after cleanup ran.
     */
    public function suppressForOrder(string $orderId, string $reason): int
    {
        $order = Order::query()->forOwner()->findOrFail($orderId);
        $this->assertOwnerBoundaryForMutation($order, __METHOD__);

        return OrderOutboxMessage::query()
            ->forOwner()
            ->where('order_id', $orderId)
            ->where('owner_type', $order->owner_type)
            ->where('owner_id', $order->owner_id)
            ->whereIn('status', [OutboxStatus::Pending->value, OutboxStatus::Failed->value])
            ->update([
                'status' => OutboxStatus::Suppressed->value,
                'claimed_at' => null,
                'next_retry_at' => null,
                'last_error' => $reason,
                'updated_at' => CarbonImmutable::now(),
            ]);
    }

    /**
     * Live-dispatch staged rows, serialized with lifecycle changes only for
     * the short claim transaction. Rows are claimed before dispatch and the
     * dispatch itself runs without holding an order row lock.
     *
     * @param  list<string|null>  $ids
     */
    public function dispatchReplayable(string $orderId, array $ids, string $transactionId, string $gateway): void
    {
        $prepared = (new Order)->getConnection()->transaction(function () use ($orderId, $ids, $transactionId, $gateway): ?array {
            $locked = Order::query()
                ->withoutGlobalScope(OwnerScope::class)
                ->whereKey($orderId)
                ->lockForUpdate()
                ->first();

            if (! $locked instanceof Order
                || $locked->status instanceof Canceled
                || $locked->status instanceof Refunded
                || $locked->status instanceof Fraud
                || ($locked->hasOwner() && $locked->owner === null)) {
                return null;
            }

            $this->assertOwnerBoundaryForMutation($locked, __METHOD__);

            if ($ids === [null, null] && ! config('orders.outbox.enabled', true)) {
                return ['order' => $locked, 'owner' => $locked->owner, 'rows' => [], 'disabled' => true];
            }

            $candidates = OrderOutboxMessage::query()
                ->withoutGlobalScope(OwnerScope::class)
                ->where('order_id', $locked->getKey())
                ->whereIn('id', array_values(array_filter($ids)))
                ->where('status', OutboxStatus::Pending->value)
                ->where('owner_type', $locked->owner_type)
                ->where('owner_id', $locked->owner_id)
                ->where('transaction_id', $transactionId)
                ->where('gateway', $gateway)
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $claimed = [];

            foreach (array_unique(array_filter($ids)) as $id) {
                $row = $candidates->get($id);

                if (! $row instanceof OrderOutboxMessage || ! in_array($row->event_class, OrderOutboxMessage::REPLAYABLE_EVENTS, true)) {
                    continue;
                }

                $updated = OrderOutboxMessage::query()
                    ->withoutGlobalScope(OwnerScope::class)
                    ->whereKey($id)
                    ->where('status', OutboxStatus::Pending->value)
                    ->update([
                        'status' => OutboxStatus::Relaying->value,
                        'claimed_at' => CarbonImmutable::now(),
                        'updated_at' => CarbonImmutable::now(),
                    ]);

                if ($updated === 1) {
                    $claimed[] = ['id' => (string) $id, 'event_class' => $row->event_class];
                }
            }

            return ['order' => $locked, 'owner' => $locked->owner, 'rows' => $claimed, 'disabled' => false];
        });

        if ($prepared === null) {
            return;
        }

        /** @var Order $order */
        $order = $prepared['order'];
        $owner = $prepared['owner'];

        if ($prepared['disabled']) {
            OwnerContext::withOwner($owner, static function () use ($order, $transactionId, $gateway): void {
                event(new OrderProcessingStarted($order, $transactionId, $gateway));
                event(new OrderFulfillmentRequired($order, $transactionId, $gateway));
            });

            return;
        }

        foreach ($prepared['rows'] as $row) {
            $eventClass = $row['event_class'];

            try {
                OwnerContext::withOwner($owner, static fn () => event(new $eventClass($order, $transactionId, $gateway)));

                OrderOutboxMessage::query()
                    ->withoutGlobalScope(OwnerScope::class)
                    ->whereKey($row['id'])
                    ->where('status', OutboxStatus::Relaying->value)
                    ->update([
                        'status' => OutboxStatus::Relayed->value,
                        'relayed_at' => CarbonImmutable::now(),
                        'claimed_at' => null,
                        'next_retry_at' => null,
                        'last_error' => null,
                        'updated_at' => CarbonImmutable::now(),
                    ]);
            } catch (Throwable $exception) {
                OrderOutboxMessage::query()
                    ->withoutGlobalScope(OwnerScope::class)
                    ->whereKey($row['id'])
                    ->where('status', OutboxStatus::Relaying->value)
                    ->update([
                        'status' => OutboxStatus::Failed->value,
                        'claimed_at' => null,
                        'next_retry_at' => CarbonImmutable::now()->addSeconds((int) config('orders.outbox.retry_base_seconds', 60)),
                        'last_error' => $exception->getMessage(),
                        'updated_at' => CarbonImmutable::now(),
                    ]);

                Log::warning('orders.outbox.live_dispatch_failed', [
                    'outbox_id' => $row['id'],
                    'order_id' => $orderId,
                    'event_class' => $eventClass,
                    'message' => $exception->getMessage(),
                ]);

                throw $exception;
            }
        }
    }
}
