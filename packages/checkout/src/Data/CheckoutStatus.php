<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Data;

enum CheckoutStatus: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case AwaitingPayment = 'awaiting_payment';
    case PaymentProcessing = 'payment_processing';
    case PaymentFailed = 'payment_failed';
    case Completed = 'completed';
    case Cancelled = 'cancelled';
    case Expired = 'expired';
}
