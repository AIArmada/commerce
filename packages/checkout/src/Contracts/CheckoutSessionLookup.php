<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Contracts;

use AIArmada\Checkout\Data\CheckoutRecoveryData;

interface CheckoutSessionLookup
{
    public function latestForCart(string $cartId, ?string $ownerType, int | string | null $ownerId): ?CheckoutRecoveryData;

    /** @return array<array-key, mixed>|null */
    public function allocationsForOrder(string $sessionId, string $orderId, ?string $ownerType, int | string | null $ownerId): ?array;
}
