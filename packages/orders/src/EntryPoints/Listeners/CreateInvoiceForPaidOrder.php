<?php

declare(strict_types=1);

namespace AIArmada\Orders\EntryPoints\Listeners;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Orders\Contracts\OrderDocuments;
use AIArmada\Orders\Events\OrderPaid;
use AIArmada\Orders\Models\Order;

final readonly class CreateInvoiceForPaidOrder
{
    public function __construct(
        private OrderDocuments $creator,
    ) {}

    public function handle(OrderPaid $event): void
    {
        if (! config('orders.integrations.docs.enabled', false)) {
            return;
        }

        $owner = OwnerContext::fromTypeAndIdOrFail($event->owner_type, $event->owner_id);

        OwnerContext::withOwner($owner, function () use ($event): void {
            $order = Order::query()->forOwner(includeGlobal: false)->find($event->order->getKey());

            if (! $order instanceof Order
                || $order->owner_type !== $event->owner_type
                || (string) $order->owner_id !== (string) $event->owner_id
                || ! $order->isFullyPaid()) {
                return;
            }

            $this->creator->issue((string) $order->getKey(), 'invoice', $event->transactionId, $event->gateway);
        });
    }
}
