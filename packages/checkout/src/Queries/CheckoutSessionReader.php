<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Queries;

use AIArmada\Checkout\Contracts\CheckoutSessionLookup;
use AIArmada\Checkout\Data\CheckoutRecoveryData;
use AIArmada\Checkout\Models\CheckoutSession;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

final readonly class CheckoutSessionReader implements CheckoutSessionLookup
{
    public function latestForCart(string $cartId, ?string $ownerType, int | string | null $ownerId): ?CheckoutRecoveryData
    {
        if (! Str::isUuid($cartId) || ! $this->validOwner($ownerType, $ownerId)) {
            return null;
        }

        $session = $this->forExactOwner($ownerType, $ownerId)
            ->where('cart_id', $cartId)
            ->latest('created_at')
            ->latest('id')
            ->first(['billing_data', 'payment_redirect_url']);

        if ($session === null) {
            return null;
        }

        $email = $session->billing_data['email'] ?? null;

        return new CheckoutRecoveryData(
            purchaserEmail: is_string($email) ? $email : null,
            paymentRedirectUrl: $session->payment_redirect_url,
        );
    }

    public function allocationsForOrder(string $sessionId, string $orderId, ?string $ownerType, int | string | null $ownerId): ?array
    {
        if (! Str::isUuid($sessionId) || ! $this->validOwner($ownerType, $ownerId)) {
            return null;
        }

        $session = $this->forExactOwner($ownerType, $ownerId)
            ->whereKey($sessionId)
            ->where('order_id', $orderId)
            ->first(['discount_data']);

        if ($session === null) {
            return null;
        }

        $allocations = $session->discount_data['allocations'] ?? [];

        return is_array($allocations) ? $allocations : [];
    }

    private function validOwner(?string $ownerType, int | string | null $ownerId): bool
    {
        return ($ownerType === null && $ownerId === null)
            || ($ownerType !== null && $ownerType !== '' && $ownerId !== null && (string) $ownerId !== '');
    }

    /** @return Builder<CheckoutSession> */
    private function forExactOwner(?string $ownerType, int | string | null $ownerId): Builder
    {
        return CheckoutSession::withoutOwnerScope()
            ->where('owner_type', $ownerType)
            ->where('owner_id', $ownerId === null ? null : (string) $ownerId);
    }
}
