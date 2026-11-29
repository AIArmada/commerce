<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Support;

use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\Checkout\States\Completed;
use Carbon\CarbonImmutable;
use Throwable;

final readonly class CheckoutCallbackTokenPolicy
{
    public function isValid(CheckoutSession $session, string $providedToken): bool
    {
        $paymentData = $session->payment_data ?? [];
        $expectedToken = $paymentData['callback_token'] ?? null;
        $createdAt = $paymentData['callback_token_created_at'] ?? null;
        $consumedAt = $paymentData['callback_token_consumed_at'] ?? null;

        if (! is_string($expectedToken)
            || $expectedToken === ''
            || ! is_string($createdAt)
            || $createdAt === ''
            || (is_string($consumedAt) && ! ($session->status instanceof Completed))
        ) {
            return false;
        }

        try {
            $expiresAt = CarbonImmutable::parse($createdAt)
                ->addSeconds((int) config('checkout.payment.callback_token_ttl', 0));
        } catch (Throwable) {
            return false;
        }

        if ($expiresAt->isPast()) {
            return false;
        }

        return hash_equals($expectedToken, $providedToken);
    }
}
