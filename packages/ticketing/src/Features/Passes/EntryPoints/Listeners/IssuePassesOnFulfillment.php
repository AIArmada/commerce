<?php

declare(strict_types=1);

namespace AIArmada\Ticketing\Features\Passes\EntryPoints\Listeners;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Orders\Events\OrderFulfillmentRequired;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\States\Canceled;
use AIArmada\Orders\States\Fraud;
use AIArmada\Orders\States\Refunded;
use AIArmada\Ticketing\Features\Passes\Actions\IssuePassesForOrderAction;
use AIArmada\Ticketing\Features\Passes\Models\Pass;
use AIArmada\Ticketing\Features\Passes\Models\PassHolder;
use RuntimeException;

final readonly class IssuePassesOnFulfillment
{
    public function __construct(private IssuePassesForOrderAction $issuePasses) {}

    public function handle(OrderFulfillmentRequired $event): void
    {
        $owner = OwnerContext::fromTypeAndIdOrFail($event->owner_type, $event->owner_id);

        OwnerContext::withOwner($owner, function () use ($event): void {
            $reference = $event->order;

            (new Order)->getConnection()->transaction(function () use ($event, $reference): void {
                $order = Order::query()
                    ->forOwner(includeGlobal: false)
                    ->whereKey($reference->getKey())
                    ->lockForUpdate()
                    ->first();

                if (! $order instanceof Order
                    || $order->owner_type !== $event->owner_type
                    || (string) $order->owner_id !== (string) $event->owner_id
                    || $order->status instanceof Canceled
                    || $order->status instanceof Fraud
                    || $order->status instanceof Refunded) {
                    return;
                }

                $this->assertSameConnection($order);

                $this->issuePasses->handle($order);
            });
        });
    }

    private function assertSameConnection(Order $order): void
    {
        $orderConnection = $order->getConnection()->getName();
        $passConnection = (new Pass)->getConnection()->getName();
        $holderConnection = (new PassHolder)->getConnection()->getName();

        if ($orderConnection !== $passConnection || $orderConnection !== $holderConnection) {
            throw new RuntimeException('Pass fulfillment requires the order, pass, and pass holder models to use the same database connection.');
        }
    }
}
