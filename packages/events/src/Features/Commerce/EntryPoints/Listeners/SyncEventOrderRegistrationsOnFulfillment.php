<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Commerce\EntryPoints\Listeners;

use AIArmada\CommerceSupport\Support\CrossConnectionTransaction;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Features\Commerce\Actions\SyncEventOrderRegistrationsAction;
use AIArmada\Events\Platform\CommerceIntegration;
use AIArmada\Events\Platform\ModelResolver;
use AIArmada\Orders\Events\OrderFulfillmentRequired;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\States\Canceled;
use AIArmada\Orders\States\Fraud;
use AIArmada\Orders\States\Refunded;

final class SyncEventOrderRegistrationsOnFulfillment
{
    public function __construct(
        private readonly SyncEventOrderRegistrationsAction $syncRegistrations,
        private readonly CrossConnectionTransaction $transactions,
    ) {}

    public function handle(OrderFulfillmentRequired $event): void
    {
        if (! CommerceIntegration::aiArmadaOrderFulfillmentAvailable()) {
            return;
        }

        $owner = OwnerContext::fromTypeAndIdOrFail($event->owner_type, $event->owner_id);

        OwnerContext::withOwner($owner, function () use ($event): void {
            $orderConnection = (new Order)->getConnection();
            $registrationClass = ModelResolver::registrationClass();
            $registrationConnection = (new $registrationClass)->getConnection();

            $this->transactions->run($orderConnection, $registrationConnection, function () use ($event): void {
                $reference = $event->order;

                $liveOrder = Order::query()
                    ->forOwner(includeGlobal: false)
                    ->whereKey($reference->getKey())
                    ->lockForUpdate()
                    ->first();

                if (! $liveOrder instanceof Order
                    || $liveOrder->owner_type !== $event->owner_type
                    || (string) $liveOrder->owner_id !== (string) $event->owner_id
                    || $liveOrder->status instanceof Canceled
                    || $liveOrder->status instanceof Fraud
                    || $liveOrder->status instanceof Refunded) {
                    return;
                }

                $this->syncRegistrations->handle(
                    (string) $liveOrder->getKey(),
                    Order::class,
                    $event->gateway === 'free' ? 'free' : 'paid',
                );
            });
        });
    }
}
