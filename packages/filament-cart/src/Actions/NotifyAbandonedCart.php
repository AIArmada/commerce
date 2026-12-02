<?php

declare(strict_types=1);

namespace AIArmada\FilamentCart\Actions;

use AIArmada\Cart\Events\CartAbandoned;
use AIArmada\Cart\Features\Snapshots\Models\CartSnapshot;
use AIArmada\Cart\Runtime\CartInstanceManager;
use AIArmada\Checkout\Contracts\CheckoutSessionLookup;
use AIArmada\CommerceSupport\Support\AbsoluteHttpUrl;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\FilamentCart\Notifications\CartAbandonedNotification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Notification;
use Throwable;

final readonly class NotifyAbandonedCart
{
    public function execute(CartAbandoned $event): void
    {
        if (! app()->bound(CheckoutSessionLookup::class)) {
            return;
        }

        try {
            $owner = OwnerContext::fromTypeAndIdOrFail($event->ownerType, $event->ownerId);
        } catch (Throwable) {
            return;
        }

        $cart = OwnerContext::withOwner($owner, function () use ($event, $owner): ?CartSnapshot {
            return CartSnapshot::query()->forOwner($owner, false)->find($event->cartId);
        });

        if ($cart === null) {
            return;
        }

        $liveCartId = $this->resolveLiveCartId($cart, $owner);

        if ($liveCartId === null) {
            return;
        }

        $session = app(CheckoutSessionLookup::class)->latestForCart(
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

        $items = is_array($cart->items) ? array_values($cart->items) : [];
        $firstItem = $items[0] ?? [];
        $itemAttributes = is_array($firstItem['attributes'] ?? null) ? $firstItem['attributes'] : [];
        $offerName = is_string($firstItem['name'] ?? null) ? $firstItem['name'] : 'Event';
        $preferredDate = $itemAttributes['preferred_date'] ?? null;
        $formattedTotal = $cart->formatMoney($cart->total);
        $retryUrl = $this->resolveRetryUrl($session->paymentRedirectUrl);

        Notification::route('mail', $purchaserEmail)->notify(new CartAbandonedNotification([
            'offer_name' => $offerName,
            'preferred_date' => is_string($preferredDate) ? $preferredDate : null,
            'formatted_total' => $formattedTotal,
            'retry_url' => $retryUrl,
        ]));
    }

    private function resolveLiveCartId(CartSnapshot $snapshot, ?Model $owner): ?string
    {
        return OwnerContext::withOwner($owner, function () use ($snapshot): ?string {
            $cart = app(CartInstanceManager::class)->resolve($snapshot->instance, $snapshot->identifier);

            return $cart->getId();
        });
    }

    private function resolveRetryUrl(?string $candidate): string
    {
        $fallback = (string) config('app.url');

        if (! is_string($candidate) || $candidate === '') {
            return $fallback;
        }

        if (filter_var($candidate, FILTER_VALIDATE_URL) === false) {
            return $fallback;
        }

        $scheme = mb_strtolower((string) parse_url($candidate, PHP_URL_SCHEME));

        if (! in_array($scheme, ['http', 'https'], true)) {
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
