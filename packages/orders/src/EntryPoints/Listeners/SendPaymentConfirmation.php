<?php

declare(strict_types=1);

namespace AIArmada\Orders\EntryPoints\Listeners;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Orders\Events\OrderPaid;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\Notifications\PaymentConfirmationNotification;
use Illuminate\Support\Facades\Notification;

final readonly class SendPaymentConfirmation
{
    public function handle(OrderPaid $event): void
    {
        if (! (bool) config('orders.notifications.payment_confirmation.enabled', true)) {
            return;
        }

        $owner = OwnerContext::fromTypeAndIdOrFail($event->owner_type, $event->owner_id);

        OwnerContext::withOwner($owner, static function () use ($event): void {
            $order = Order::query()->forOwner(includeGlobal: false)->find($event->order->getKey());

            if (! $order instanceof Order
                || $order->owner_type !== $event->owner_type
                || (string) $order->owner_id !== (string) $event->owner_id) {
                return;
            }

            $notification = new PaymentConfirmationNotification($order, $event->transactionId, $event->gateway);
            $recipient = $order->routeNotificationForMail($notification);

            if ($recipient !== null) {
                Notification::route('mail', $recipient)->notify($notification);
            }
        });
    }
}
