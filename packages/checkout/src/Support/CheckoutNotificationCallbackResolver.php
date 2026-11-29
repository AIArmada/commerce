<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Support;

use AIArmada\Checkout\Data\PaymentStatus;
use Illuminate\Support\Arr;

final readonly class CheckoutNotificationCallbackResolver
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function resolveCallbackType(array $payload): ?string
    {
        return match ($this->extractPaymentStatus($payload)) {
            PaymentStatus::Completed => 'success',
            PaymentStatus::Failed => 'failure',
            PaymentStatus::Cancelled => 'cancel',
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function extractPaymentStatus(array $payload): PaymentStatus
    {
        $status = Arr::get($payload, 'data.object.payment_status')
            ?? Arr::get($payload, 'data.object.status')
            ?? Arr::get($payload, 'status');
        $status = is_string($status) ? mb_strtolower(mb_trim($status)) : '';

        return match ($status) {
            'paid', 'completed', 'succeeded', 'complete' => PaymentStatus::Completed,
            'pending', 'created', 'processing', 'unpaid' => PaymentStatus::Pending,
            'failed', 'error', 'payment_failed' => PaymentStatus::Failed,
            'cancelled', 'canceled', 'expired' => PaymentStatus::Cancelled,
            'refunded' => PaymentStatus::Refunded,
            'partially_refunded' => PaymentStatus::PartiallyRefunded,
            'pending_refund', 'attempted_refund' => PaymentStatus::Processing,
            default => PaymentStatus::Processing,
        };
    }
}
