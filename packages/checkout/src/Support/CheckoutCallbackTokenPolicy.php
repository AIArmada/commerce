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

        $ttl = (int) config('checkout.payment.callback_token_ttl', 0);

        if ($ttl <= 0 || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/D', $createdAt) !== 1) {
            return false;
        }

        $parsed = date_parse($createdAt);

        if ($parsed['warning_count'] !== 0 || $parsed['error_count'] !== 0) {
            return false;
        }

        try {
            $issuedAt = CarbonImmutable::parse($createdAt);
            $expiresAt = $issuedAt->addSeconds($ttl);
        } catch (Throwable) {
            return false;
        }

        $now = CarbonImmutable::now();

        if ($issuedAt->greaterThan($now) || $expiresAt->lessThanOrEqualTo($now)) {
            return false;
        }

        return hash_equals($expectedToken, $providedToken);
    }
}
