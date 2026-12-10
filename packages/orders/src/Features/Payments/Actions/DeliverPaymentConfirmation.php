<?php

declare(strict_types=1);

namespace AIArmada\Orders\Features\Payments\Actions;

use AIArmada\CommerceSupport\Persistence\OwnerCache;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Orders\Features\Payments\Api\PaymentConfirmationDelivery;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\Notifications\PaymentConfirmationNotification;
use BadMethodCallException;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;

final readonly class DeliverPaymentConfirmation implements PaymentConfirmationDelivery
{
    public function deliver(
        string $orderId,
        ?string $ownerType,
        string | int | null $ownerId,
        string $transactionId,
        string $gateway,
    ): void {
        $owner = OwnerContext::fromTypeAndIdOrFail($ownerType, $ownerId);

        OwnerContext::withOwner($owner, static function () use ($orderId, $ownerType, $ownerId, $transactionId, $gateway, $owner): void {
            $order = Order::query()->forOwner(includeGlobal: false)->find($orderId);

            if (! $order instanceof Order
                || $order->owner_type !== $ownerType
                || (string) $order->owner_id !== (string) $ownerId) {
                return;
            }

            $notification = new PaymentConfirmationNotification($order, $transactionId, $gateway);
            $recipient = $order->routeNotificationForMail($notification);

            if ($recipient === null) {
                return;
            }

            $key = OwnerCache::key($owner, 'orders-payment-confirmation-' . hash('sha256', (string) $order->getKey() . '|' . $transactionId));

            $store = Cache::store('orders.payment-confirmation')->getStore();

            if (! $store instanceof LockProvider) {
                throw new BadMethodCallException('The orders.payment-confirmation cache store does not support locks.');
            }

            $store->lock($key . '.lock', 60)->block(10, static function () use ($key, $recipient, $notification): void {
                if (Cache::store('orders.payment-confirmation')->has($key)) {
                    return;
                }

                Notification::sendNow(Notification::route('mail', $recipient), $notification);

                Cache::store('orders.payment-confirmation')->put($key, true, CarbonImmutable::now()->addDays(7));
            });
        });
    }
}
