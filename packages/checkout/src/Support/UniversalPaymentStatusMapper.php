<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Support;

use AIArmada\Checkout\Data\PaymentStatus;
use AIArmada\CommerceSupport\Contracts\Payment\PaymentStatus as UniversalPaymentStatus;

/**
 * Maps commerce-support's universal PaymentStatus enum into checkout's
 * boundary PaymentStatus enum and callback types.
 */
final readonly class UniversalPaymentStatusMapper
{
    public static function toCheckoutStatus(UniversalPaymentStatus $status): PaymentStatus
    {
        return match ($status) {
            UniversalPaymentStatus::CREATED,
            UniversalPaymentStatus::PENDING => PaymentStatus::Pending,
            UniversalPaymentStatus::PROCESSING,
            UniversalPaymentStatus::AUTHORIZED,
            UniversalPaymentStatus::REQUIRES_ACTION => PaymentStatus::Processing,
            UniversalPaymentStatus::PAID => PaymentStatus::Completed,
            UniversalPaymentStatus::PARTIALLY_REFUNDED => PaymentStatus::PartiallyRefunded,
            UniversalPaymentStatus::REFUNDED => PaymentStatus::Refunded,
            UniversalPaymentStatus::FAILED,
            UniversalPaymentStatus::DISPUTED => PaymentStatus::Failed,
            UniversalPaymentStatus::CANCELLED,
            UniversalPaymentStatus::EXPIRED => PaymentStatus::Cancelled,
        };
    }

    public static function toCallbackType(UniversalPaymentStatus $status): ?string
    {
        return match (self::toCheckoutStatus($status)) {
            PaymentStatus::Completed => 'success',
            PaymentStatus::Failed => 'failure',
            PaymentStatus::Cancelled => 'cancel',
            default => null,
        };
    }
}
