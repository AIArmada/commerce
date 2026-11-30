<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Support;

use AIArmada\Checkout\Data\CheckoutResult;
use AIArmada\Checkout\Data\CheckoutStatus;
use AIArmada\Checkout\Data\PaymentFailureOrigin;
use AIArmada\Checkout\Models\CheckoutSession;

final readonly class CheckoutResultFactory
{
    public static function success(CheckoutSession $session, ?string $orderId = null): CheckoutResult
    {
        return new CheckoutResult(
            success: true,
            status: CheckoutStatus::Completed,
            sessionId: $session->id,
            orderId: $orderId ?? $session->order_id,
            paymentId: $session->payment_id,
            message: 'Checkout completed successfully',
        );
    }

    /** @param array<string, string> $errors */
    public static function failed(
        CheckoutSession $session,
        string $message,
        array $errors = [],
        ?PaymentFailureOrigin $failureOrigin = null,
    ): CheckoutResult {
        return new CheckoutResult(
            success: false,
            status: CheckoutStatus::from($session->status->name()),
            sessionId: $session->id,
            message: $message,
            errors: $errors,
            failureOrigin: $failureOrigin,
        );
    }

    public static function awaitingPayment(CheckoutSession $session, string $redirectUrl): CheckoutResult
    {
        return new CheckoutResult(
            success: false,
            status: CheckoutStatus::AwaitingPayment,
            sessionId: $session->id,
            redirectUrl: $redirectUrl,
            message: 'Awaiting payment completion',
        );
    }

    /**
     * A payment attempt owned by another flow is still in flight. The caller
     * must wait for its outcome instead of driving a second charge.
     */
    public static function processing(CheckoutSession $session, ?string $message = null): CheckoutResult
    {
        return new CheckoutResult(
            success: false,
            status: CheckoutStatus::from($session->status->name()),
            sessionId: $session->id,
            orderId: $session->order_id,
            paymentId: $session->payment_id,
            message: $message ?? 'Payment is being processed',
            metadata: ['processing' => true],
        );
    }

    /**
     * The current attempt generation's outcome is unknown or unrecorded and
     * must be reconciled against the same frozen charge identity. Callers can
     * distinguish recovery-in-progress from a newly failed checkout.
     */
    public static function reconciliation(CheckoutSession $session, ?string $message = null): CheckoutResult
    {
        return new CheckoutResult(
            success: false,
            status: CheckoutStatus::from($session->status->name()),
            sessionId: $session->id,
            orderId: $session->order_id,
            paymentId: $session->payment_id,
            message: $message ?? 'Payment is being reconciled',
            metadata: ['processing' => true, 'reconciliation' => true],
        );
    }
}
