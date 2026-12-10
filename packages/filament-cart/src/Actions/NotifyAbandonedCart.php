<?php

declare(strict_types=1);

namespace AIArmada\FilamentCart\Actions;

use AIArmada\Cart\Events\CartAbandoned;
use AIArmada\Cart\Features\Snapshots\Api\SnapshotsApi;
use AIArmada\Cart\Support\CartMoney;
use AIArmada\Checkout\Contracts\CheckoutSessionLookup;
use AIArmada\CommerceSupport\Support\AbsoluteHttpUrl;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\FilamentCart\Notifications\CartAbandonedNotification;
use Illuminate\Support\Facades\Notification;
use Throwable;

final readonly class NotifyAbandonedCart
{
    public function __construct(
        private SnapshotsApi $snapshots,
        private ?CheckoutSessionLookup $checkoutSessions = null,
    ) {}

    public function execute(CartAbandoned $event): void
    {
        $checkoutSessions = $this->checkoutSessions;

        if ($checkoutSessions === null) {
            return;
        }

        try {
            $owner = OwnerContext::fromTypeAndIdOrFail($event->ownerType, $event->ownerId);
        } catch (Throwable) {
            return;
        }

        $recovery = $this->snapshots->abandonedCartRecoveryData($event->cartId, $event->ownerType, $event->ownerId);

        if ($recovery === null) {
            return;
        }

        $liveCartId = $this->snapshots->liveCartId($recovery->instance, $recovery->identifier, $event->ownerType, $event->ownerId);

        if ($liveCartId === null) {
            return;
        }

        $session = $checkoutSessions->latestForCart(
            $liveCartId,
            $owner?->getMorphClass(),
            $owner?->getKey(),
        );

        if ($session === null) {
            return;
        }

        $purchaserEmail = $session->purchaserEmail;

        if (! is_string($purchaserEmail) || filter_var($purchaserEmail, FILTER_VALIDATE_EMAIL) === false) {
            return;
        }

        $formattedTotal = CartMoney::formatMinor($recovery->total, $recovery->currency);
        $retryUrl = $this->resolveRetryUrl($session->paymentRedirectUrl);

        Notification::route('mail', $purchaserEmail)->notify(new CartAbandonedNotification([
            'offer_name' => $recovery->firstItemName ?? 'Event',
            'preferred_date' => $recovery->preferredDate,
            'formatted_total' => $formattedTotal,
            'retry_url' => $retryUrl,
        ]));
    }

    private function resolveRetryUrl(?string $candidate): string
    {
        $fallback = (string) config('app.url');

        $candidate = AbsoluteHttpUrl::normalize($candidate);

        if ($candidate === null) {
            return $fallback;
        }

        $allowedHosts = config('filament-cart.notifications.abandoned_cart.allowed_retry_hosts', []);

        if (is_array($allowedHosts) && $allowedHosts !== []) {
            $host = mb_strtolower((string) parse_url($candidate, PHP_URL_HOST));
            $allowed = array_map(static fn (mixed $value): string => mb_strtolower((string) $value), $allowedHosts);

            if (! in_array($host, $allowed, true)) {
                return $fallback;
            }
        }

        return $candidate;
    }
}
