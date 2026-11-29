<?php

declare(strict_types=1);

namespace AIArmada\Orders\EntryPoints\Listeners;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Orders\Events\OrderPaid;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\Notifications\PaymentConfirmationNotification;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;

final class SendPaymentConfirmation implements ShouldQueueAfterCommit
{
    public int $tries = 3;

    public int $backoff = 60;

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

            if ($recipient === null) {
                return;
            }

            $key = 'orders.payment-confirmation.' . hash('sha256', (string) $order->getKey() . '|' . $event->transactionId);

            if (Cache::add($key, true, CarbonImmutable::now()->addDays(7))) {
                Notification::route('mail', $recipient)->notify($notification);
            }
        });
    }
}
