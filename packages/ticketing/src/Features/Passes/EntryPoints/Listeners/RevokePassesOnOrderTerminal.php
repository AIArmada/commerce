<?php

declare(strict_types=1);

namespace AIArmada\Ticketing\Features\Passes\EntryPoints\Listeners;

use AIArmada\CommerceSupport\Support\CrossConnectionTransaction;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Orders\Events\OrderCanceled;
use AIArmada\Orders\Events\OrderFlaggedAsFraud;
use AIArmada\Orders\Events\OrderRefunded;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\States\Canceled;
use AIArmada\Orders\States\Fraud;
use AIArmada\Orders\States\Refunded;
use AIArmada\Ticketing\Features\Passes\Actions\RevokePassesForOrderAction;
use AIArmada\Ticketing\Features\Passes\Models\Pass;

final readonly class RevokePassesOnOrderTerminal
{
    public function __construct(
        private RevokePassesForOrderAction $revokePasses,
        private CrossConnectionTransaction $transactions,
    ) {}

    public function handle(OrderCanceled | OrderFlaggedAsFraud | OrderRefunded $event): void
    {
        $owner = OwnerContext::fromTypeAndIdOrFail($event->owner_type, $event->owner_id);

        OwnerContext::withOwner($owner, function () use ($event): void {
            $orderConnection = (new Order)->getConnection();
            $passConnection = (new Pass)->getConnection();

            $this->transactions->run($orderConnection, $passConnection, function () use ($event): void {
                $order = Order::query()
                    ->forOwner(includeGlobal: false)
                    ->whereKey($event->order->getKey())
                    ->lockForUpdate()
                    ->first();

                if (! $order instanceof Order
                    || $order->owner_type !== $event->owner_type
                    || (string) $order->owner_id !== (string) $event->owner_id
                    || ! $this->matchesTerminalEvent($event, $order)) {
                    return;
                }

                $this->revokePasses->handle((string) $order->getKey(), $event->reason);
            });
        });
    }

    private function matchesTerminalEvent(
        OrderCanceled | OrderFlaggedAsFraud | OrderRefunded $event,
        Order $order,
    ): bool {
        return match (true) {
            $event instanceof OrderCanceled => $order->status instanceof Canceled,
            $event instanceof OrderFlaggedAsFraud => $order->status instanceof Fraud,
            $event instanceof OrderRefunded => $order->status instanceof Refunded,
        };
    }
}
